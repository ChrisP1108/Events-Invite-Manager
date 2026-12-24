<?php

declare(strict_types=1);

namespace EventsInviteManager\Tests;

use EventsInviteManager\Services\Registry\RegistryFetchException;
use EventsInviteManager\Services\Registry\RegistryNormalizer;
use EventsInviteManager\Services\Registry\RegistrySettings;

require_once __DIR__ . '/RegistryTestCase.php';

/**
 * Validation and normalisation of MyRegistry's gift list.
 */
final class RegistryNormalizerTest extends RegistryTestCase
{
    public function testTheFixtureNormalizes(): void
    {
        $result = (new RegistryNormalizer())->normalize($this->fixtureData(), self::REGISTRY_ID);
        $gifts  = array_column($result['gifts'], null, 'gift_id');

        $this->assertSame(7, count($gifts));
        $this->assertSame('available', $gifts[9000001]['status']);
        $this->assertSame('partially_purchased', $gifts[9000002]['status']);
        $this->assertSame(3, $gifts[9000002]['remaining']);
        $this->assertSame('purchased', $gifts[9000003]['status']);
        $this->assertSame('unavailable', $gifts[9000004]['status']);
        $this->assertSame('available', $gifts[9000005]['status']);
        // isPurchased with units still needed contradicts itself: an admin should look at it.
        $this->assertSame('needs_review', $gifts[9000006]['status']);
        $this->assertTrue(in_array('purchased_flag_with_remaining', $gifts[9000006]['issues'], true));

        // Entities decoded once, to plain text.
        $this->assertSame('Stand Mixer® Pro 5-Quart', $gifts[9000001]['title']);
        $this->assertSame('Bath Towels, Set of 6 "Plush" & Soft', $gifts[9000002]['title']);

        // Prices in minor units; a lower sale price wins and the regular price is kept.
        $this->assertSame(34995, $gifts[9000001]['price_minor']);
        $this->assertSame(8066, $gifts[9000005]['price_minor']);
        $this->assertSame(8799, $gifts[9000005]['regular_price_minor']);
        $this->assertSame('USD', $gifts[9000005]['currency']);
        $this->assertSame('', $gifts[9000005]['image_url']);
        $this->assertSame('Silver', $gifts[9000005]['color']);

        $this->assertSame(
            'https://www.myregistry.com/Visitors/Giftlist/PurchaseAssistant.aspx?registryId=7000001&giftId=9000001',
            $gifts[9000001]['purchase_url']
        );

        $totals = $result['totals'];
        $this->assertSame(7, $totals['products']);
        $this->assertSame(1, $totals['products_fully_purchased']);
        $this->assertSame(1, $totals['products_unavailable']);
        $this->assertSame(1, $totals['products_needs_review']);
        // Units: 1 + 4 + 1 + 8 + 1 + 2 + 10 requested; 0 + 1 + 1 + 0 + 0 + 1 + 0 purchased.
        $this->assertSame(27, $totals['units_requested']);
        $this->assertSame(3, $totals['units_purchased']);
    }

    public function testAValidEmptyListIsAccepted(): void
    {
        $result = (new RegistryNormalizer())->normalize($this->fixtureData(fn(array $d) => ['gifts' => []] + $d), self::REGISTRY_ID);

        $this->assertSame([], $result['gifts']);
        $this->assertSame(0, $result['totals']['products']);
    }

    public function testIncompleteOrMalformedListsAreRejected(): void
    {
        $cases = [
            'missing gifts'   => [fn(array $d) => array_diff_key($d, ['gifts' => 1]), 'missing_gifts'],
            'gifts object'    => [fn(array $d) => ['gifts' => ['a' => 1]] + $d, 'malformed_gifts'],
            'gifts string'    => [fn(array $d) => ['gifts' => 'none'] + $d, 'malformed_gifts'],
            'filtered'        => [fn(array $d) => ['isFiltered' => true] + $d, 'filtered_result'],
            'filtered null'   => [fn(array $d) => ['isFiltered' => null] + $d, 'filtered_result'],
            'other registry'  => [fn(array $d) => ['registryUrl' => 'https://www.myregistry.com/Visitors/?registryId=123'] + $d, 'registry_mismatch'],
            'duplicate gift'  => [fn(array $d) => ['gifts' => [$d['gifts'][0], $d['gifts'][0]]] + $d, 'duplicate_gift'],
            'string gift id'  => [fn(array $d) => self::changeGift($d, 0, ['giftId' => '9000001']), 'malformed_gift'],
            'no title'        => [fn(array $d) => self::changeGift($d, 0, ['title' => '  ']), 'malformed_gift'],
            'string desired'  => [fn(array $d) => self::changeGift($d, 0, ['desired' => '1']), 'malformed_gift'],
            'negative'        => [fn(array $d) => self::changeGift($d, 0, ['received' => -1]), 'malformed_gift'],
            'flag not bool'   => [fn(array $d) => self::changeGift($d, 0, ['isPurchased' => 0]), 'malformed_gift'],
        ];

        foreach ($cases as $label => [$change, $code]) {
            try {
                (new RegistryNormalizer())->normalize($this->fixtureData($change), self::REGISTRY_ID);
                throw new AssertionFailed("{$label}: expected {$code}");
            } catch (RegistryFetchException $e) {
                $this->assertSame($code, $e->errorCode, $label);
                $this->assertFalse($e->transient, $label);
            }
        }
    }

    public function testOptionalFieldsDegradeQuietly(): void
    {
        $data = self::changeGift($this->fixtureData(), 0, [
            'price'           => 'n/a',
            'currencyCode'    => 'dollars',
            'imageUrl'        => 'http://insecure.example/img.jpg',
            'giftUrl'         => 'https://evil.example/x',
            'giftPurchaseUrl' => 'https://evil.example/buy',
            'websiteDisplayName' => null,
        ]);
        unset($data['gifts'][1]['salePrice'], $data['gifts'][1]['color']);

        $gift = (new RegistryNormalizer())->normalize($data, self::REGISTRY_ID)['gifts'][0];

        $this->assertSame(null, $gift['price_minor']);
        $this->assertSame('', $gift['currency']);
        $this->assertSame('', $gift['image_url']);
        $this->assertSame('', $gift['gift_url']);
        $this->assertSame('', $gift['retailer']);
        // An untrusted purchase link is dropped and flagged, so guests never see the item as buyable.
        $this->assertSame('', $gift['purchase_url']);
        $this->assertTrue(in_array('purchase_link_untrusted', $gift['issues'], true));
        $this->assertSame('needs_review', $gift['status']);
    }

    public function testAPurchaseLinkForAnotherGiftIsNotTrusted(): void
    {
        $data = self::changeGift($this->fixtureData(), 0, [
            'giftPurchaseUrl' => 'https://www.myregistry.com/Visitors/Giftlist/PurchaseAssistant.aspx?registryId=7000001&giftId=1',
        ]);

        $gift = (new RegistryNormalizer())->normalize($data, self::REGISTRY_ID)['gifts'][0];
        $this->assertSame('', $gift['purchase_url']);
    }

    public function testUnsupportedContentIsCountedNotShown(): void
    {
        $result = (new RegistryNormalizer())->normalize($this->fixtureData(fn(array $d) => ['cashGifts' => [['id' => 1]], 'linkRegistries' => [[], []]] + $d), self::REGISTRY_ID);

        $this->assertSame(['cash_gifts' => 1, 'linked_registries' => 2], $result['unsupported']);
    }

    public function testMoneyFormatting(): void
    {
        $this->assertSame('$1,234.50', RegistryNormalizer::formatMoney(123450, 'USD'));
        $this->assertSame('', RegistryNormalizer::formatMoney(null, 'USD'));
        $this->assertTrue(str_contains(RegistryNormalizer::formatMoney(1500, 'EUR'), '15.00'));
    }

    public function testRegistryUrlsAreParsedStrictly(): void
    {
        $parsed = RegistrySettings::parseRegistryUrl('https://www.myregistry.com/wedding-registry/jamie-stone-and-chris-paschall-scottsdale-az/5548078');
        $this->assertSame(5548078, $parsed['registry_id']);
        $this->assertSame(5548078, RegistrySettings::parseRegistryUrl('http://myregistry.com/Visitors/?registryId=5548078')['registry_id']);

        foreach ([
            '',
            'not a url',
            'https://evil.example/wedding-registry/x/5548078',
            'https://www.myregistry.com.evil.example/x/5548078',
            'https://user:pass@www.myregistry.com/x/5548078',
            'https://www.myregistry.com:8443/x/5548078',
            'https://www.myregistry.com/wedding-registry/no-id',
            'https://www.myregistry.com/x/0',
            'https://www.myregistry.com/x/99999999999',
            'javascript:alert(1)',
        ] as $url) {
            $this->assertSame(null, RegistrySettings::parseRegistryUrl($url), $url);
        }
    }

    private static function changeGift(array $data, int $index, array $changes): array
    {
        $data['gifts'][$index] = $changes + $data['gifts'][$index];

        return $data;
    }
}
