<?php

declare(strict_types=1);

namespace EventsInviteManager\Tests;

use EventsInviteManager\Database\DatabaseManager;
use EventsInviteManager\Models\Gift;
use EventsInviteManager\Services\Registry\RegistryService;
use EventsInviteManager\Services\Registry\RegistrySettings;
use EventsInviteManager\Services\Registry\RegistrySyncService;

require_once __DIR__ . '/RegistryTestCase.php';

/**
 * What guests get from GET /eim/v1/registry, GET /eim/v1/dashboard and the
 * theme's GET /wedding/v1/event-registry once a snapshot exists.
 */
final class RegistryGuestApiTest extends RegistryTestCase
{
    /** @var int[] */
    private array $giftIds = [];

    public function tearDown(): void
    {
        global $wpdb;

        foreach ($this->giftIds as $id) {
            $wpdb->delete(DatabaseManager::giftPurchasesTable(), ['gift_id' => $id]);
            Gift::delete($id);
        }

        parent::tearDown();
    }

    public function testACompletedInvitationSeesOnlyBuyableImportedGifts(): void
    {
        [$f, $inv] = $this->completedFamily();
        $this->syncedIntegration([$f['parent']]);
        $this->httpLog = [];

        $response = $this->rest('GET', 'registry', ['confirmation_code' => $inv['code']]);
        $this->assertSame(200, $response['status'], (string) wp_json_encode($response['data']));

        $external = $response['data']['registry']['external_gifts'];
        $ids      = array_column($external, 'gift_id');
        sort($ids);

        // Purchased, unavailable and contradictory items are left out.
        $this->assertSame([9000001, 9000002, 9000005, 9000007], $ids);

        $towels = $this->byGift($external, 9000002);
        $this->assertSame('myregistry:7000001:9000002', $towels['key']);
        $this->assertSame(3, $towels['remaining']);
        $this->assertSame(true, $towels['is_partially_purchased']);
        $this->assertSame('Bath Towels, Set of 6 "Plush" & Soft', $towels['title']);
        $this->assertSame('$24.99', $towels['formatted_price']);
        $this->assertSame('https://www.myregistry.com/Visitors/Giftlist/PurchaseAssistant.aspx?registryId=7000001&giftId=9000002', $towels['purchase_url']);

        $mirror = $this->byGift($external, 9000005);
        $this->assertSame('$80.66', $mirror['formatted_price']);
        $this->assertSame('$87.99', $mirror['formatted_regular_price']);

        // Nothing raw or private leaves the server.
        $json = (string) wp_json_encode($response['data']);
        foreach (['notes', 'giftPurchaseUrl', 'ownerDisplayName', 'structuredContent', 'jsonrpc', 'Mcp-Session', 'purchased_by', 'last_error', 'visitorPassword', $inv['code'] . '"'] as $secret) {
            $this->assertFalse(str_contains($json, '"' . $secret) || str_contains($json, $secret . '":'), $secret);
        }
        $this->assertFalse(str_contains(implode(' ', array_column($external, 'purchase_url')), $inv['code']), 'the code is not in outbound links');

        $source = $response['data']['registry']['sources'][0];
        $this->assertSame('myregistry:7000001', $source['source_id']);
        $this->assertSame('fresh', $source['state']);
        $this->assertSame(7, $source['products_total']);

        // Reading never contacts MyRegistry, whatever the guest sends.
        $this->rest('GET', 'registry', ['confirmation_code' => $inv['code'], 'registry_id' => 1, 'sync' => 1, 'refresh' => 1]);
        $this->rest('GET', 'dashboard', ['confirmation_code' => $inv['code']]);
        $this->assertSame([], $this->httpLog);
        $this->assertSame([], $this->registryCronEvents(), 'and queues nothing');
    }

    public function testTheDashboardCarriesTheCombinedRegistry(): void
    {
        [$f, $inv] = $this->completedFamily();
        $this->syncedIntegration([$f['parent']]);

        $response = $this->rest('GET', 'dashboard', ['confirmation_code' => $inv['code']]);
        $this->assertSame(200, $response['status']);
        $this->assertSame(4, count($response['data']['registry']['external_gifts']));

        $entry = array_values(array_filter($response['data']['events'], static fn(array $e): bool => $e['event_id'] === $f['parent']))[0];
        $this->assertSame(4, count($entry['registry']['external_gifts']));
    }

    public function testRefusalsKeepTheirUsualShape(): void
    {
        $f   = $this->fx->family(['children' => 1]);
        $inv = $this->fx->invitation($f['parent'], ['Alex']);
        $this->syncedIntegration([$f['parent']]);

        $unknown = $this->rest('GET', 'registry', ['confirmation_code' => 'NOPE-' . wp_generate_password(10, false)]);
        $this->assertSame(404, $unknown['status']);
        $this->assertSame(false, $unknown['data']['success']);
        $this->assertTrue(isset($unknown['data']['message']));
        $this->assertFalse(isset($unknown['data']['registry']));

        // Not answered yet: the RSVP comes first, with the next step.
        $incomplete = $this->rest('GET', 'registry', ['confirmation_code' => $inv['code']]);
        $this->assertSame(403, $incomplete['status']);
        $this->assertSame(false, $incomplete['data']['success']);
        $this->assertTrue(is_string($incomplete['data']['next_action']));
        $this->assertFalse(isset($incomplete['data']['registry']));

        $missing = $this->rest('GET', 'registry', []);
        $this->assertSame(400, $missing['status']);
    }

    public function testADeclinedButCompletedInvitationFollowsTheAttendanceFilter(): void
    {
        $f   = $this->fx->family(['children' => 1]);
        $inv = $this->fx->invitation($f['parent'], ['Alex']);
        $this->answer($inv, $f, 'declined', 'declined');
        $this->syncedIntegration([$f['parent']]);

        // The site's theme turns the attendance rule off.
        $this->assertSame(false, (bool) apply_filters('eim_guest_content_requires_attendance', true), 'theme filter loaded');
        $allowed = $this->rest('GET', 'registry', ['confirmation_code' => $inv['code']]);
        $this->assertSame(4, count($allowed['data']['registry']['external_gifts']));

        $on = static fn(): bool => true;
        add_filter('eim_guest_content_requires_attendance', $on, 99);
        try {
            $denied = $this->rest('GET', 'registry', ['confirmation_code' => $inv['code']]);
            $this->assertSame([], $denied['data']['registry']['external_gifts'] ?? []);
            $this->assertSame([], $this->themeRegistry($inv['code'], $f['parent'])['data']['registry']['external_gifts'] ?? []);
        } finally {
            remove_filter('eim_guest_content_requires_attendance', $on, 99);
        }
    }

    public function testChildEventGiftsComeFromTheThemeRouteForThatChildOnly(): void
    {
        [$f, $inv] = $this->completedFamily();
        $child = $f['children'][0];
        $this->syncedIntegration([$child]);

        $theme = $this->themeRegistry($inv['code'], $child);
        $this->assertSame(200, $theme['status'], (string) wp_json_encode($theme['data']));
        $this->assertSame(4, count($theme['data']['registry']['external_gifts']));
        $this->assertSame(false, $theme['data']['registry']['include_local']);
        $this->assertSame('fresh', $theme['data']['registry']['sources'][0]['state']);

        // The parent itself has no integration: its local gifts as before.
        $parent = $this->themeRegistry($inv['code'], $f['parent']);
        $this->assertSame([], $parent['data']['registry']['external_gifts']);
        $this->assertSame(true, $parent['data']['registry']['include_local']);

        // Someone else's event is refused.
        $other = $this->fx->family(['children' => 0]);
        $this->syncedIntegration([$other['parent']], true);
        $this->assertSame(404, $this->themeRegistry($inv['code'], $other['parent'])['status']);

        // A child whose inherited invitation group is missing is refused.
        global $wpdb;
        $wpdb->delete(DatabaseManager::invitationGroupsTable(), ['event_id' => $child]);
        $this->assertSame(404, $this->themeRegistry($inv['code'], $child)['status']);
    }

    public function testTheSameGiftThroughTwoEventsIsListedOnce(): void
    {
        $service = $this->services()['service'];
        [$f]     = $this->completedFamily();
        $this->syncedIntegration([$f['parent'], $f['children'][0]]);

        $combined = RegistryService::combine([
            $service->guestPayloadForEvent(\EventsInviteManager\Models\Event::find($f['parent'])),
            $service->guestPayloadForEvent(\EventsInviteManager\Models\Event::find($f['children'][0])),
        ]);

        $this->assertSame(4, count($combined['external_gifts']));
        $this->assertSame(1, count($combined['sources']));
        $mixer = $this->byGift($combined['external_gifts'], 9000001);
        $this->assertSame([$f['parent'], $f['children'][0]], $mixer['event_ids']);
    }

    public function testLocalAndImportedGiftsStaySeparate(): void
    {
        [$f, $inv] = $this->completedFamily();
        $local     = $this->localGift($f['parent'], 'Hand-made quilt');
        $integration = $this->syncedIntegration([$f['parent']]);
        $settings  = new RegistrySettings();

        // With an integration, local gifts only show when switched on.
        $off = $this->rest('GET', 'registry', ['confirmation_code' => $inv['code']])['data']['registry'];
        $this->assertSame([], $off['gifts']);
        $this->assertSame(false, $off['include_local']);
        $purchase = $this->rest('POST', 'registry/purchase', ['confirmation_code' => $inv['code'], 'event_id' => $f['parent'], 'gift_id' => $local]);
        $this->assertSame(404, $purchase['status'], 'a hidden local gift cannot be marked');

        $settings->setIncludeLocal($f['parent'], true);
        $on = $this->rest('GET', 'registry', ['confirmation_code' => $inv['code']])['data']['registry'];
        $this->assertSame(['Hand-made quilt'], array_column($on['gifts'], 'name'));
        $this->assertSame('local', $on['gifts'][0]['source']);
        $this->assertSame(4, count($on['external_gifts']));
        $this->assertSame(['local', 'myregistry'], array_column($on['sources'], 'type'));

        // Local purchase tracking still works for local gifts and only them.
        $marked = $this->rest('POST', 'registry/purchase', ['confirmation_code' => $inv['code'], 'event_id' => $f['parent'], 'gift_id' => $local]);
        $this->assertSame(200, $marked['status'], (string) wp_json_encode($marked['data']));
        $this->assertSame(404, $this->rest('POST', 'registry/purchase', ['confirmation_code' => $inv['code'], 'event_id' => $f['parent'], 'gift_id' => 9000001])['status']);

        // Disabling the integration restores the event's old behaviour.
        $settings->setIncludeLocal($f['parent'], false);
        $settings->setEnabled($integration['id'], false);
        $old = $this->rest('GET', 'registry', ['confirmation_code' => $inv['code']])['data']['registry'];
        $this->assertSame(1, count($old['gifts']));
        $this->assertSame([], $old['external_gifts']);
    }

    public function testStaleAndMissingSnapshotsAreReportedNotBroken(): void
    {
        [$f, $inv] = $this->completedFamily();
        $integration = $this->integration([$f['parent']]);

        // Never synced: no gifts, the source says so, the request still succeeds.
        $never = $this->rest('GET', 'registry', ['confirmation_code' => $inv['code']]);
        $this->assertSame(200, $never['status']);
        $this->assertSame('unavailable', $never['data']['registry']['sources'][0]['state']);
        $this->assertSame([], $never['data']['registry']['external_gifts']);

        // An old snapshot is still served, marked stale.
        $s = $this->services();
        $this->now -= 5 * HOUR_IN_SECONDS;
        $this->queueGiftList();
        $s['sync']->run($integration['id'], 'scheduled');
        $stale = $this->rest('GET', 'registry', ['confirmation_code' => $inv['code']])['data']['registry'];
        $this->assertSame('stale', $stale['sources'][0]['state']);
        $this->assertSame(4, count($stale['external_gifts']));
        $this->assertTrue($stale['sources'][0]['age_seconds'] >= 5 * HOUR_IN_SECONDS);
    }

    public function testGuestResponsesAreNotCached(): void
    {
        [$f, $inv] = $this->completedFamily();
        $this->syncedIntegration([$f['parent']]);

        foreach (['/eim/v1/registry' => ['confirmation_code' => $inv['code']], '/eim/v1/dashboard' => ['confirmation_code' => $inv['code']], '/wedding/v1/event-registry' => ['confirmation_code' => $inv['code'], 'event_id' => $f['parent']]] as $route => $params) {
            $request = new \WP_REST_Request('GET', $route);
            $request->set_query_params($params);
            $response = rest_ensure_response(rest_do_request($request));
            // rest_post_dispatch runs in serve_request(); apply it as the server would.
            $response = apply_filters('rest_post_dispatch', $response, rest_get_server(), $request);
            $headers  = $response->get_headers();

            $this->assertTrue(str_contains((string) ($headers['Cache-Control'] ?? ''), 'no-store'), $route);
            $this->assertTrue(str_contains((string) ($headers['Cache-Control'] ?? ''), 'private'), $route);
        }
    }

    // ── Helpers ──────────────────────────────────────────────────────────────

    /** A family whose RSVP is complete: attending the ceremony, declining the children. */
    private function completedFamily(): array
    {
        $f   = $this->fx->family(['children' => 1]);
        $inv = $this->fx->invitation($f['parent'], ['Alex', 'Sam']);
        $this->answer($inv, $f, 'attending', 'declined');

        return [$f, $inv];
    }

    private function answer(array $inv, array $f, string $parent, string $children): void
    {
        $events = [];
        foreach (array_merge([$f['parent']], $f['children']) as $eventId) {
            $events[] = ['event_id' => $eventId, 'members' => array_map(static fn(int $id): array => [
                'invitee_id'  => $id,
                'rsvp_status' => $eventId === $f['parent'] ? $parent : $children,
            ], $inv['members'])];
        }

        $saved = $this->save($inv['code'], ['events' => $events]);
        $this->assertTrue($saved['data']['is_complete'] ?? false, 'RSVP complete: ' . wp_json_encode($saved['data']));
    }

    /** An integration for the events, synced from the fixture. */
    private function syncedIntegration(array $eventIds, bool $otherRegistry = false): array
    {
        $overrides = $otherRegistry ? ['name' => 'Other', 'registry_url' => 'https://www.myregistry.com/Visitors/?registryId=7000002'] : [];
        $integration = $this->integration($eventIds, $overrides);
        $data = $otherRegistry ? $this->fixtureData(function (array $d) {
            $d['registryUrl'] = 'https://www.myregistry.com/Visitors/?registryId=7000002';
            foreach ($d['gifts'] as $i => $gift) {
                $d['gifts'][$i]['giftPurchaseUrl'] = str_replace('registryId=7000001', 'registryId=7000002', $gift['giftPurchaseUrl']);
            }
            return $d;
        }) : null;

        $this->queueGiftList($data);
        $result = $this->services()['sync']->run($integration['id'], 'scheduled');
        $this->assertSame('success', $result['result'], 'sync: ' . $result['reason']);
        $this->now += RegistrySyncService::COOLDOWN + 1;

        return $integration;
    }

    private function localGift(int $eventId, string $name): int
    {
        $gift = Gift::create(['name' => $name, 'price_cents' => 4500, 'website_url' => 'https://example.com/quilt']);
        $this->giftIds[] = $gift->id;
        Gift::addToEvent($gift->id, $eventId);

        return $gift->id;
    }

    private function themeRegistry(string $code, int $eventId): array
    {
        $request = new \WP_REST_Request('GET', '/wedding/v1/event-registry');
        $request->set_query_params(['confirmation_code' => $code, 'event_id' => $eventId]);
        $response = rest_do_request($request);
        $data     = $response->get_data();

        return ['status' => $response->get_status(), 'data' => is_array($data) ? $data : []];
    }

    private function byGift(array $gifts, int $giftId): array
    {
        foreach ($gifts as $gift) {
            if ($gift['gift_id'] === $giftId) {
                return $gift;
            }
        }

        throw new AssertionFailed("gift {$giftId} not listed");
    }
}
