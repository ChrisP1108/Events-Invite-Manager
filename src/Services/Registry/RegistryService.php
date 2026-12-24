<?php

declare(strict_types=1);

namespace EventsInviteManager\Services\Registry;

if (!defined('ABSPATH')) exit;

use EventsInviteManager\Models\Category;
use EventsInviteManager\Models\Event;
use EventsInviteManager\Models\Gift;
use EventsInviteManager\Models\InvitationGroup;

/**
 * Builds every registry payload from local data: the plugin's GET /dashboard
 * and GET /registry, and the theme's GET /wedding/v1/event-registry. It
 * never contacts MyRegistry; synchronisation is RegistrySyncService's job.
 *
 * Source selection per event:
 *   - local EIM gifts, unless the event has an enabled integration and
 *     "include local gifts" is off (RegistrySettings::includeLocalGifts());
 *   - each enabled MyRegistry integration assigned to the event, from its
 *     last successful snapshot.
 *
 * Guests see only products they can still buy: available or partially
 * purchased, with remaining quantity and a trusted purchase link. Fully
 * purchased, unavailable and "needs review" products are filtered out here,
 * on the server; administrators see the complete snapshot through
 * adminItems(). Local gifts keep their existing payload and purchase flags.
 *
 * External gifts are identified by `myregistry:{registryId}:{giftId}` and are
 * never local Gift IDs, so they can't reach the local purchase endpoint.
 */
class RegistryService
{
    public const SOURCE_LOCAL      = 'local';
    public const SOURCE_MYREGISTRY = 'myregistry';

    /** A snapshot older than this many sync intervals is reported as stale. */
    public const STALE_INTERVALS = 3;

    public const GUEST_STATUSES = [RegistryNormalizer::STATUS_AVAILABLE, RegistryNormalizer::STATUS_PARTIAL];

    private RegistrySettings $settings;
    private RegistryStore $store;

    /** @var callable(): int */
    private $clock;

    /** @var array<int, array{id: int, name: string, label: string}>|null */
    private ?array $categories = null;

    public function __construct(RegistrySettings $settings, RegistryStore $store, ?callable $clock = null)
    {
        $this->settings = $settings;
        $this->store    = $store;
        $this->clock    = $clock ?? static fn(): int => time();
    }

    public static function fromDefaults(): self
    {
        return new self(new RegistrySettings(), new RegistryStore());
    }

    public function settings(): RegistrySettings
    {
        return $this->settings;
    }

    public function store(): RegistryStore
    {
        return $this->store;
    }

    // ── Guest payloads ───────────────────────────────────────────────────────

    /**
     * The guest registry for one authorised event.
     *
     * `count`, `purchased_count`, `available_count` and `gifts` describe local
     * gifts exactly as before; `external_gifts` and `sources` are new.
     *
     * @return array<string,mixed>
     */
    public function guestPayloadForEvent(Event $event, ?InvitationGroup $viewerGroup = null): array
    {
        $includeLocal = $this->settings->includeLocalGifts($event->id);
        $local        = $includeLocal ? $this->localItems($event->id, $viewerGroup) : [];
        $purchased    = count(array_filter($local, static fn(array $item): bool => !empty($item['is_purchased'])));
        $external     = [];
        $sources      = [];

        if ($includeLocal) {
            $sources[] = ['source_id' => self::SOURCE_LOCAL, 'type' => self::SOURCE_LOCAL, 'state' => 'fresh'];
        }

        foreach ($this->settings->enabledForEvent($event->id) as $integration) {
            [$source, $gifts] = $this->guestSource($integration, $event->id);
            $sources[] = $source;
            array_push($external, ...$gifts);
        }

        return [
            'count'           => count($local),
            'purchased_count' => $purchased,
            'available_count' => count($local) - $purchased,
            'gifts'           => $local,
            'include_local'   => $includeLocal,
            'external_gifts'  => $external,
            'sources'         => $sources,
        ];
    }

    /** The empty payload used when an event's guest content isn't allowed. */
    public function emptyGuestPayload(): array
    {
        return [
            'count'           => 0,
            'purchased_count' => 0,
            'available_count' => 0,
            'gifts'           => [],
            'include_local'   => true,
            'external_gifts'  => [],
            'sources'         => [],
        ];
    }

    /**
     * Combines several events' payloads: local gifts stay per event; the same
     * MyRegistry gift reached through several events appears once (its
     * `event_ids` lists them all). Gifts are never merged by title.
     * `include_local` is true when any of the events shows local gifts (or
     * there are no events).
     *
     * @param array<int, array<string,mixed>> $payloads
     * @return array<string,mixed>
     */
    public static function combine(array $payloads): array
    {
        $local        = [];
        $external     = [];
        $sources      = [];
        $includeLocal = $payloads === [];

        foreach ($payloads as $payload) {
            array_push($local, ...($payload['gifts'] ?? []));
            $includeLocal = $includeLocal || ($payload['include_local'] ?? true);

            foreach ($payload['external_gifts'] ?? [] as $gift) {
                $key = $gift['key'];
                if (isset($external[$key])) {
                    $external[$key]['event_ids'] = array_values(array_unique([...$external[$key]['event_ids'], ...$gift['event_ids']]));
                    sort($external[$key]['event_ids']);
                } else {
                    $external[$key] = $gift;
                }
            }

            foreach ($payload['sources'] ?? [] as $source) {
                $sources[$source['source_id']] ??= $source;
            }
        }

        $purchased = count(array_filter($local, static fn(array $item): bool => !empty($item['is_purchased'])));

        return [
            'count'           => count($local),
            'purchased_count' => $purchased,
            'available_count' => count($local) - $purchased,
            'gifts'           => $local,
            'include_local'   => $includeLocal,
            'external_gifts'  => array_values($external),
            'sources'         => array_values($sources),
        ];
    }

    /**
     * The guest payload for one local gift (unchanged fields, plus categories).
     *
     * @param array<string,mixed>|null $purchase
     * @return array<string,mixed>
     */
    public function localGiftPayload(Gift $gift, int $eventId, ?array $purchase = null, ?InvitationGroup $viewerGroup = null, array $categories = []): array
    {
        $isPurchased       = !empty($purchase['is_purchased']);
        $ownerGroupId      = isset($purchase['purchased_by_group_id']) ? (int) $purchase['purchased_by_group_id'] : null;
        $ownedByViewer     = $viewerGroup !== null && $ownerGroupId !== null && $ownerGroupId === $viewerGroup->id;
        $imageThumbnailUrl = $gift->imageUrl('thumbnail');
        $imageFullUrl      = $gift->imageUrl('full');
        $imageUrl          = $gift->imageUrl('medium');
        if ($imageUrl === '') {
            $imageUrl = $imageFullUrl !== '' ? $imageFullUrl : $imageThumbnailUrl;
        }

        return [
            'id'                         => $gift->id,
            'source'                     => self::SOURCE_LOCAL,
            'event_id'                   => $eventId,
            'name'                       => $gift->name,
            'description'                => $gift->description,
            'price_cents'                => $gift->priceCents,
            'formatted_price'            => $gift->formattedPrice(),
            'website_url'                => $gift->websiteUrl,
            'image_attachment_id'        => $gift->imageAttachmentId,
            'image_alt'                  => $gift->imageAttachmentId > 0 ? ($gift->imageAltText() ?: $gift->name) : '',
            'image_thumbnail_url'        => $imageThumbnailUrl,
            'image_url'                  => $imageUrl,
            'image_full_url'             => $imageFullUrl,
            'categories'                 => $categories,
            'is_purchased'               => $isPurchased,
            'purchased_at'               => $isPurchased ? ($purchase['purchased_at'] ?? null) : null,
            'purchased_by_current_group' => $ownedByViewer,
            'can_mark_purchased'         => !$isPurchased || $ownedByViewer,
            'can_unmark_purchased'       => $ownedByViewer,
        ];
    }

    // ── Admin projections ────────────────────────────────────────────────────

    /**
     * Every cached product of an integration with its local metadata, filtered and sorted.
     *
     * @param array{query?: string, field?: string, status?: string, category?: string, retailer?: string, sort?: string, order?: string} $args
     * @return array<int, array<string,mixed>>
     */
    public function adminItems(array $integration, array $args = []): array
    {
        $snapshot = $this->store->snapshot($integration);
        if ($snapshot === null) {
            return [];
        }

        $meta = $this->store->metadata($integration['registry_id']);
        $rows = [];

        foreach ($snapshot['gifts'] as $gift) {
            $entry   = $meta[$gift['gift_id']] ?? ['description' => '', 'category_ids' => []];
            $cats    = $this->categoryPayloads($entry['category_ids']);
            $rows[]  = $gift + [
                'key'                 => self::externalKey($integration['registry_id'], $gift['gift_id']),
                'description'         => $entry['description'],
                'categories'          => $cats,
                'category_ids'        => array_column($cats, 'id'),
                'formatted_price'     => RegistryNormalizer::formatMoney($gift['price_minor'], $gift['currency']),
                'formatted_regular_price' => RegistryNormalizer::formatMoney($gift['regular_price_minor'], $gift['currency']),
            ];
        }

        $query    = mb_strtolower(trim((string) ($args['query'] ?? '')));
        $field    = (string) ($args['field'] ?? '');
        $status   = (string) ($args['status'] ?? '');
        $category = (string) ($args['category'] ?? '');
        $retailer = (string) ($args['retailer'] ?? '');

        $rows = array_values(array_filter($rows, static function (array $row) use ($query, $field, $status, $category, $retailer): bool {
            if ($status !== '' && $row['status'] !== $status) {
                return false;
            }
            if ($retailer !== '' && $row['retailer'] !== $retailer) {
                return false;
            }
            if ($category === 'uncategorized' && $row['category_ids'] !== []) {
                return false;
            }
            if ($category !== '' && $category !== 'uncategorized' && !in_array((int) $category, $row['category_ids'], true)) {
                return false;
            }
            if ($query === '') {
                return true;
            }

            $haystacks = match ($field) {
                'title'       => [$row['title']],
                'retailer'    => [$row['retailer']],
                'description' => [$row['description']],
                'notes'       => [$row['notes']],
                default       => [$row['title'], $row['retailer'], $row['description'], $row['notes'], implode(' ', array_column($row['categories'], 'label'))],
            };

            foreach ($haystacks as $text) {
                if (str_contains(mb_strtolower($text), $query)) {
                    return true;
                }
            }

            return false;
        }));

        return self::sortAdminRows($rows, (string) ($args['sort'] ?? 'position'), (string) ($args['order'] ?? 'asc'));
    }

    public const ADMIN_SORTS = ['position', 'title', 'retailer', 'price', 'desired', 'received', 'remaining', 'status', 'categories'];

    /** Retailer names present in an integration's snapshot, for the filter. */
    public function retailers(array $integration): array
    {
        $snapshot = $this->store->snapshot($integration);
        $names    = array_values(array_unique(array_filter(array_column($snapshot['gifts'] ?? [], 'retailer'))));
        natcasesort($names);

        return array_values($names);
    }

    /**
     * Freshness of an integration's snapshot.
     *
     * @return array{state: string, age_seconds: ?int, synced_at: ?int}
     *         state: fresh | stale | unavailable
     */
    public function freshness(array $integration, ?array $snapshot = null): array
    {
        $snapshot ??= $this->store->snapshot($integration);

        if ($snapshot === null) {
            return ['state' => 'unavailable', 'age_seconds' => null, 'synced_at' => null];
        }

        $syncedAt = (int) $snapshot['synced_at'];
        $age      = max(0, ($this->clock)() - $syncedAt);
        $limit    = self::STALE_INTERVALS * $this->settings->intervalSeconds($integration);

        return ['state' => $age > $limit ? 'stale' : 'fresh', 'age_seconds' => $age, 'synced_at' => $syncedAt];
    }

    public static function externalKey(int $registryId, int $giftId): string
    {
        return self::SOURCE_MYREGISTRY . ':' . $registryId . ':' . $giftId;
    }

    public static function sourceId(int $registryId): string
    {
        return self::SOURCE_MYREGISTRY . ':' . $registryId;
    }

    /**
     * All categories as payloads keyed by ID.
     *
     * @return array<int, array{id: int, name: string, label: string}>
     */
    public function categoryLibrary(): array
    {
        if ($this->categories === null) {
            $this->categories = [];
            foreach (Category::all() as $category) {
                $this->categories[$category->id] = [
                    'id'    => $category->id,
                    'name'  => $category->name,
                    'label' => $category->parentName ? $category->parentName . ' › ' . $category->name : $category->name,
                ];
            }
        }

        return $this->categories;
    }

    // ── Internals ────────────────────────────────────────────────────────────

    /**
     * @return array{0: array<string,mixed>, 1: array<int, array<string,mixed>>}
     */
    private function guestSource(array $integration, int $eventId): array
    {
        $snapshot  = $this->store->snapshot($integration);
        $freshness = $this->freshness($integration, $snapshot);
        $totals    = $snapshot['totals'] ?? RegistryNormalizer::totals([]);
        $source    = [
            'source_id'                => self::sourceId($integration['registry_id']),
            'type'                     => self::SOURCE_MYREGISTRY,
            'state'                    => $freshness['state'],
            'last_synced_at'           => $freshness['synced_at'] !== null ? gmdate('c', $freshness['synced_at']) : null,
            'age_seconds'              => $freshness['age_seconds'],
            'products_total'           => $totals['products'],
            'products_available'       => $totals['products_available'] + $totals['products_partially_purchased'],
            'products_fully_purchased' => $totals['products_fully_purchased'],
            'products_unavailable'     => $totals['products_unavailable'],
            'products_needs_review'    => $totals['products_needs_review'],
        ];

        if ($snapshot === null) {
            return [$source, []];
        }

        $meta  = $this->store->metadata($integration['registry_id']);
        $gifts = [];

        foreach ($snapshot['gifts'] as $gift) {
            if (!in_array($gift['status'], self::GUEST_STATUSES, true) || $gift['remaining'] <= 0 || $gift['purchase_url'] === '') {
                continue;
            }

            $entry   = $meta[$gift['gift_id']] ?? ['description' => '', 'category_ids' => []];
            $gifts[] = [
                'key'                     => self::externalKey($integration['registry_id'], $gift['gift_id']),
                'source'                  => self::SOURCE_MYREGISTRY,
                'source_id'               => $source['source_id'],
                'registry_id'             => $integration['registry_id'],
                'gift_id'                 => $gift['gift_id'],
                'position'                => $gift['position'],
                'title'                   => $gift['title'],
                // Local override only: MyRegistry's response has no verified product-description field.
                'description'             => $entry['description'],
                'image_url'               => $gift['image_url'],
                'retailer'                => $gift['retailer'],
                'price_minor'             => $gift['price_minor'],
                'currency'                => $gift['currency'],
                'formatted_price'         => RegistryNormalizer::formatMoney($gift['price_minor'], $gift['currency']),
                'formatted_regular_price' => RegistryNormalizer::formatMoney($gift['regular_price_minor'], $gift['currency']),
                'desired'                 => $gift['desired'],
                'received'                => $gift['received'],
                'remaining'               => $gift['remaining'],
                'is_partially_purchased'  => $gift['status'] === RegistryNormalizer::STATUS_PARTIAL,
                'purchase_url'            => $gift['purchase_url'],
                'categories'              => $this->categoryPayloads($entry['category_ids']),
                'event_ids'               => [$eventId],
            ];
        }

        return [$source, $gifts];
    }

    /** @return array<int, array<string,mixed>> */
    private function localItems(int $eventId, ?InvitationGroup $viewerGroup): array
    {
        $gifts      = Gift::forEvent($eventId, '', 'name', 'asc');
        $purchases  = Gift::purchaseDetailsForEvent($eventId);
        $categories = Category::forEntities('gift', array_map(static fn(Gift $g): int => $g->id, $gifts));

        return array_map(fn(Gift $gift): array => $this->localGiftPayload(
            $gift,
            $eventId,
            $purchases[$gift->id] ?? null,
            $viewerGroup,
            array_map(static fn(Category $c): array => [
                'id'    => $c->id,
                'name'  => $c->name,
                'label' => $c->parentName ? $c->parentName . ' › ' . $c->name : $c->name,
            ], $categories[$gift->id] ?? [])
        ), $gifts);
    }

    /**
     * Existing categories for stored IDs (deleted categories drop out).
     *
     * @param int[] $ids
     * @return array<int, array{id: int, name: string, label: string}>
     */
    private function categoryPayloads(array $ids): array
    {
        $library = $this->categoryLibrary();
        $out     = [];
        foreach ($ids as $id) {
            if (isset($library[$id])) {
                $out[] = $library[$id];
            }
        }

        return $out;
    }

    /** @param array<int, array<string,mixed>> $rows */
    private static function sortAdminRows(array $rows, string $sort, string $order): array
    {
        $sort = in_array($sort, self::ADMIN_SORTS, true) ? $sort : 'position';
        $mul  = $order === 'desc' ? -1 : 1;

        usort($rows, static function (array $a, array $b) use ($sort, $mul): int {
            $cmp = match ($sort) {
                'title'      => strnatcasecmp($a['title'], $b['title']),
                'retailer'   => strnatcasecmp($a['retailer'], $b['retailer']),
                // Unknown prices sort last in both directions.
                'price'      => $a['price_minor'] === null || $b['price_minor'] === null
                    ? ($a['price_minor'] === null ? 1 : 0) - ($b['price_minor'] === null ? 1 : 0)
                    : strcmp($a['currency'], $b['currency']) * 1000 + ($a['price_minor'] <=> $b['price_minor']) * $mul,
                'desired', 'received', 'remaining' => ($a[$sort] <=> $b[$sort]) * $mul,
                'status'     => strcmp($a['status'], $b['status']) * $mul,
                'categories' => strnatcasecmp(implode(', ', array_column($a['categories'], 'label')), implode(', ', array_column($b['categories'], 'label'))) * $mul,
                default      => ($a['position'] <=> $b['position']) * $mul,
            };

            if (in_array($sort, ['title', 'retailer'], true)) {
                $cmp *= $mul;
            }

            return $cmp !== 0 ? $cmp : $a['position'] <=> $b['position'];
        });

        return $rows;
    }
}
