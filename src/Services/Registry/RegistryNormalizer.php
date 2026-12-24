<?php

declare(strict_types=1);

namespace EventsInviteManager\Services\Registry;

if (!defined('ABSPATH')) exit;

/**
 * Validates a `list_gifts_registry` response (`structuredContent.data`) and
 * turns it into an allowlisted, plain-text snapshot.
 *
 * The response is accepted only as a whole:
 *
 *   - `gifts` must be present and a JSON array. An explicit empty array is a
 *     valid, empty registry; a missing or non-array value is rejected.
 *   - `isFiltered: true` means the list is incomplete and is rejected.
 *   - Every product record must have a positive integer `giftId` (unique),
 *     a non-empty string `title`, integer `desired`/`received` ≥ 0 and
 *     boolean `isPurchased`, `isPurchasedPartially` and `isUnavailable`.
 *     One bad record rejects the sync instead of publishing a partial list.
 *   - `registryUrl`, when it names a registryId, must name this registry.
 *   - `cashGifts` and `linkRegistries` are not shown on the site; when the
 *     registry has any they are counted and reported to administrators.
 *
 * Optional values degrade per product: a missing or untrusted image, link or
 * price is dropped, and a purchase link that isn't MyRegistry's Purchase
 * Assistant for this registry and gift marks the product "needs review"
 * (never offered to guests) rather than failing the sync.
 *
 * Purchase state comes from MyRegistry only. remaining = max(desired −
 * received, 0); the status flags are checked against the quantities and a
 * contradiction marks the product "needs review" for administrators.
 */
final class RegistryNormalizer
{
    public const SCHEMA_VERSION = 1;

    public const STATUS_AVAILABLE    = 'available';
    public const STATUS_PARTIAL      = 'partially_purchased';
    public const STATUS_PURCHASED    = 'purchased';
    public const STATUS_UNAVAILABLE  = 'unavailable';
    public const STATUS_NEEDS_REVIEW = 'needs_review';

    /** Upper bound on products in one registry. */
    public const MAX_GIFTS = 2000;

    private const PURCHASE_HOST = 'www.myregistry.com';
    private const PURCHASE_PATH = '/Visitors/Giftlist/PurchaseAssistant.aspx';

    /** ISO 4217 currencies without minor units. */
    private const ZERO_DECIMAL = ['BIF', 'CLP', 'DJF', 'GNF', 'ISK', 'JPY', 'KMF', 'KRW', 'PYG', 'RWF', 'UGX', 'VND', 'VUV', 'XAF', 'XOF', 'XPF'];

    /**
     * @param array<string,mixed> $data `structuredContent.data`
     * @return array{gifts: array<int, array<string,mixed>>, totals: array<string,int>, unsupported: array<string,int>}
     * @throws RegistryFetchException When the response cannot be published as a complete list.
     */
    public function normalize(array $data, int $registryId): array
    {
        if (!array_key_exists('gifts', $data)) {
            throw new RegistryFetchException('missing_gifts', 'The registry response had no gift list.');
        }
        if (!is_array($data['gifts']) || ($data['gifts'] !== [] && !array_is_list($data['gifts']))) {
            throw new RegistryFetchException('malformed_gifts', 'The registry gift list was not an array.');
        }
        if (array_key_exists('isFiltered', $data) && $data['isFiltered'] !== false) {
            throw new RegistryFetchException('filtered_result', 'MyRegistry returned a filtered (incomplete) gift list.');
        }
        if (count($data['gifts']) > self::MAX_GIFTS) {
            throw new RegistryFetchException('too_many_gifts', sprintf('The registry returned more than %d gifts.', self::MAX_GIFTS));
        }

        $this->assertRegistryIdentity($data, $registryId);

        $gifts = [];
        $seen  = [];

        foreach ($data['gifts'] as $index => $raw) {
            $gift = $this->normalizeGift($raw, $index, $registryId);

            if (isset($seen[$gift['gift_id']])) {
                throw new RegistryFetchException('duplicate_gift', sprintf('The registry response listed gift %d more than once.', $gift['gift_id']));
            }
            $seen[$gift['gift_id']] = true;
            $gifts[] = $gift;
        }

        return [
            'gifts'       => $gifts,
            'totals'      => self::totals($gifts),
            'unsupported' => [
                'cash_gifts'        => is_array($data['cashGifts'] ?? null) ? count($data['cashGifts']) : 0,
                'linked_registries' => is_array($data['linkRegistries'] ?? null) ? count($data['linkRegistries']) : 0,
            ],
        ];
    }

    /**
     * Product and unit totals for a list of normalized gifts.
     *
     * @param array<int, array<string,mixed>> $gifts
     * @return array<string,int>
     */
    public static function totals(array $gifts): array
    {
        $totals = [
            'products'                     => count($gifts),
            'products_available'           => 0,
            'products_partially_purchased' => 0,
            'products_fully_purchased'     => 0,
            'products_unavailable'         => 0,
            'products_needs_review'        => 0,
            'units_requested'              => 0,
            'units_purchased'              => 0,
            'units_remaining'              => 0,
        ];

        foreach ($gifts as $gift) {
            $key = match ($gift['status']) {
                self::STATUS_AVAILABLE   => 'products_available',
                self::STATUS_PARTIAL     => 'products_partially_purchased',
                self::STATUS_PURCHASED   => 'products_fully_purchased',
                self::STATUS_UNAVAILABLE => 'products_unavailable',
                default                  => 'products_needs_review',
            };
            $totals[$key]++;
            $totals['units_requested'] += (int) $gift['desired'];
            $totals['units_purchased'] += (int) $gift['received'];
            $totals['units_remaining'] += (int) $gift['remaining'];
        }

        return $totals;
    }

    /** Decodes HTML entities once and returns single-line plain text. */
    public static function plainText(string $value, int $maxLength = 500): string
    {
        $value = html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $value = wp_strip_all_tags($value);
        $value = trim((string) preg_replace('/\s+/u', ' ', $value));

        return mb_strlen($value) > $maxLength ? mb_substr($value, 0, $maxLength - 1) . '…' : $value;
    }

    /** Formats minor units for display, e.g. 10000 USD → "$100.00". */
    public static function formatMoney(?int $minor, string $currency): string
    {
        if ($minor === null || $currency === '') {
            return '';
        }

        $decimals = in_array($currency, self::ZERO_DECIMAL, true) ? 0 : 2;
        $amount   = $minor / (10 ** $decimals);
        $symbols  = ['USD' => '$', 'CAD' => 'CA$', 'AUD' => 'A$', 'EUR' => '€', 'GBP' => '£', 'JPY' => '¥'];

        if (isset($symbols[$currency])) {
            return $symbols[$currency] . number_format($amount, $decimals);
        }

        return number_format($amount, $decimals) . ' ' . $currency;
    }

    // ── Internals ────────────────────────────────────────────────────────────

    /** @throws RegistryFetchException */
    private function assertRegistryIdentity(array $data, int $registryId): void
    {
        $url = $data['registryUrl'] ?? null;
        if (!is_string($url) || $url === '') {
            return;
        }

        $query = (string) wp_parse_url($url, PHP_URL_QUERY);
        parse_str($query, $params);
        $named = $params['registryId'] ?? $params['registryid'] ?? null;

        if (is_string($named) && ctype_digit($named) && (int) $named !== $registryId) {
            throw new RegistryFetchException('registry_mismatch', sprintf('MyRegistry answered for registry %s instead of %d.', $named, $registryId));
        }
    }

    /**
     * @return array<string,mixed>
     * @throws RegistryFetchException
     */
    private function normalizeGift(mixed $raw, int $index, int $registryId): array
    {
        $label = 'Gift #' . ($index + 1);

        if (!is_array($raw) || array_is_list($raw) && $raw !== []) {
            throw new RegistryFetchException('malformed_gift', "{$label} is not an object.");
        }

        $giftId = $raw['giftId'] ?? null;
        if (!is_int($giftId) || $giftId <= 0) {
            throw new RegistryFetchException('malformed_gift', "{$label} has no valid giftId.");
        }
        $label = 'Gift ' . $giftId;

        $title = is_string($raw['title'] ?? null) ? self::plainText($raw['title'], 300) : '';
        if ($title === '') {
            throw new RegistryFetchException('malformed_gift', "{$label} has no title.");
        }

        foreach (['desired', 'received'] as $field) {
            if (!is_int($raw[$field] ?? null) || $raw[$field] < 0) {
                throw new RegistryFetchException('malformed_gift', "{$label} has an invalid {$field} quantity.");
            }
        }
        foreach (['isPurchased', 'isPurchasedPartially', 'isUnavailable'] as $field) {
            if (!is_bool($raw[$field] ?? null)) {
                throw new RegistryFetchException('malformed_gift', "{$label} has an invalid {$field} flag.");
            }
        }

        $desired   = $raw['desired'];
        $received  = $raw['received'];
        $remaining = max($desired - $received, 0);
        $issues    = [];

        // Optional values: degrade instead of rejecting.
        $currency = is_string($raw['currencyCode'] ?? null) && preg_match('/^[A-Z]{3}$/', $raw['currencyCode']) ? $raw['currencyCode'] : '';
        $price    = $this->minor($raw['price'] ?? null, $currency);
        $sale     = $this->minor($raw['salePrice'] ?? null, $currency);
        $current  = ($sale !== null && ($price === null || $sale < $price)) ? $sale : $price;
        $regular  = ($sale !== null && $price !== null && $sale < $price) ? $price : null;

        $purchaseUrl = $this->purchaseUrl($raw['giftPurchaseUrl'] ?? null, $registryId, $giftId);
        if ($purchaseUrl === '') {
            $issues[] = 'purchase_link_untrusted';
        }

        if ($desired === 0) {
            $issues[] = 'no_requested_quantity';
        }
        if ($remaining > 0 && $raw['isPurchased']) {
            $issues[] = 'purchased_flag_with_remaining';
        }
        if ($remaining === 0 && $desired > 0 && !$raw['isPurchased']) {
            $issues[] = 'quantity_met_without_purchased_flag';
        }
        if ($received > 0 && $remaining > 0 && !$raw['isPurchasedPartially']) {
            $issues[] = 'partial_quantity_without_partial_flag';
        }
        if ($received === 0 && ($raw['isPurchasedPartially'] || $raw['isPurchased'])) {
            $issues[] = 'purchase_flag_without_quantity';
        }

        $status = match (true) {
            $raw['isUnavailable']   => self::STATUS_UNAVAILABLE,
            $issues !== []          => self::STATUS_NEEDS_REVIEW,
            $remaining === 0        => self::STATUS_PURCHASED,
            $received > 0           => self::STATUS_PARTIAL,
            default                 => self::STATUS_AVAILABLE,
        };

        return [
            'gift_id'                => $giftId,
            'position'               => $index,
            'title'                  => $title,
            'retailer'               => is_string($raw['websiteDisplayName'] ?? null) ? self::plainText($raw['websiteDisplayName'], 120) : '',
            'image_url'              => $this->httpsUrl($raw['imageUrl'] ?? null),
            'gift_url'               => $this->myRegistryUrl($raw['giftUrl'] ?? null),
            'purchase_url'           => $purchaseUrl,
            'currency'               => $current !== null ? $currency : '',
            'price_minor'            => $current,
            'regular_price_minor'    => $regular,
            'desired'                => $desired,
            'received'               => $received,
            'remaining'              => $remaining,
            'is_purchased'           => $raw['isPurchased'],
            'is_partially_purchased' => $raw['isPurchasedPartially'],
            'is_unavailable'         => $raw['isUnavailable'],
            'is_favorite'            => ($raw['isFavorite'] ?? false) === true,
            'is_offline'             => ($raw['isOffline'] ?? false) === true,
            'color'                  => is_string($raw['color'] ?? null) ? self::plainText($raw['color'], 80) : '',
            'size'                   => is_string($raw['size'] ?? null) ? self::plainText($raw['size'], 80) : '',
            // The registrant's own note; shown to administrators, never used as a product description.
            'notes'                  => is_string($raw['notes'] ?? null) ? self::plainText($raw['notes'], 500) : '',
            'status'                 => $status,
            'issues'                 => $issues,
        ];
    }

    private function minor(mixed $value, string $currency): ?int
    {
        if ($currency === '' || (!is_int($value) && !is_float($value)) || !is_finite((float) $value) || $value <= 0) {
            return null; // unknown, not zero
        }

        $decimals = in_array($currency, self::ZERO_DECIMAL, true) ? 0 : 2;
        $minor    = (int) round((float) $value * (10 ** $decimals));

        return $minor > 0 && $minor < PHP_INT_MAX ? $minor : null;
    }

    /** The canonical Purchase Assistant URL when the upstream link is exactly that for this gift; else ''. */
    private function purchaseUrl(mixed $value, int $registryId, int $giftId): string
    {
        if (!is_string($value) || $value === '') {
            return '';
        }

        $parts = wp_parse_url(trim($value));
        if (!is_array($parts) || ($parts['scheme'] ?? '') !== 'https' || strtolower($parts['host'] ?? '') !== self::PURCHASE_HOST
            || strcasecmp($parts['path'] ?? '', self::PURCHASE_PATH) !== 0 || isset($parts['user']) || isset($parts['port'])) {
            return '';
        }

        parse_str($parts['query'] ?? '', $params);
        $params = array_change_key_case($params, CASE_LOWER);

        if ((string) ($params['registryid'] ?? '') !== (string) $registryId || (string) ($params['giftid'] ?? '') !== (string) $giftId) {
            return '';
        }

        return 'https://' . self::PURCHASE_HOST . self::PURCHASE_PATH . '?registryId=' . $registryId . '&giftId=' . $giftId;
    }

    private function httpsUrl(mixed $value): string
    {
        if (!is_string($value) || $value === '' || strlen($value) > 2048) {
            return '';
        }

        $parts = wp_parse_url(trim($value));
        if (!is_array($parts) || ($parts['scheme'] ?? '') !== 'https' || empty($parts['host']) || isset($parts['user'])) {
            return '';
        }

        return esc_url_raw(trim($value), ['https']);
    }

    private function myRegistryUrl(mixed $value): string
    {
        $url  = $this->httpsUrl($value);
        $host = $url !== '' ? strtolower((string) wp_parse_url($url, PHP_URL_HOST)) : '';

        return $host === 'myregistry.com' || $host === 'www.myregistry.com' ? $url : '';
    }
}
