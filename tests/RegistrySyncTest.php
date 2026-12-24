<?php

declare(strict_types=1);

namespace EventsInviteManager\Tests;

use EventsInviteManager\Models\Event;
use EventsInviteManager\Plugin;
use EventsInviteManager\Services\Registry\RegistryScheduler;
use EventsInviteManager\Services\Registry\RegistrySettings;
use EventsInviteManager\Services\Registry\RegistryStore;
use EventsInviteManager\Services\Registry\RegistrySyncLock;
use EventsInviteManager\Services\Registry\RegistrySyncService;

require_once __DIR__ . '/RegistryTestCase.php';

/**
 * Syncing, snapshots, retries, locking and scheduling, against mocked HTTP.
 */
final class RegistrySyncTest extends RegistryTestCase
{
    public function testASuccessfulSyncStoresAValidatedSnapshot(): void
    {
        $s           = $this->services();
        $integration = $this->integration();

        $this->queueGiftList();
        $this->assertSame(['result' => 'success', 'reason' => ''], $s['sync']->run($integration['id'], 'scheduled'));
        $this->assertNoUnexpectedHttp();

        $snapshot = $s['store']->snapshot($integration);
        $this->assertSame(1, $snapshot['schema_version']);
        $this->assertSame(self::REGISTRY_ID, $snapshot['registry_id']);
        $this->assertSame($this->now, $snapshot['synced_at']);
        $this->assertSame(7, count($snapshot['gifts']));
        $this->assertSame(7, $snapshot['totals']['products']);

        $status = $s['store']->status($integration['id']);
        $this->assertSame('success', $status['state']);
        $this->assertSame($this->now, $status['last_success_at']);
        $this->assertSame(null, $status['last_error']);
        $this->assertTrue(str_contains(implode(' ', $status['warnings']), 'inconsistent'), 'needs-review warning');

        // Stored outside autoload, apart from the configuration.
        global $wpdb;
        $autoload = $wpdb->get_var($wpdb->prepare("SELECT autoload FROM {$wpdb->options} WHERE option_name = %s", RegistryStore::SNAPSHOT_PREFIX . $integration['id']));
        $this->assertTrue(in_array($autoload, ['no', 'off'], true), (string) $autoload);
    }

    public function testFailuresKeepThePreviousSnapshot(): void
    {
        $s           = $this->services();
        $integration = $this->integration();

        $this->queueGiftList();
        $s['sync']->run($integration['id'], 'scheduled');
        $good = $s['store']->snapshot($integration);

        $failures = [
            'server error' => fn() => [$this->response(500, '', [])],
            'filtered'     => fn() => $this->conversation($this->fixtureData(fn(array $d) => ['isFiltered' => true] + $d)),
            'malformed'    => fn() => $this->conversation($this->fixtureData(fn(array $d) => ['gifts' => 'oops'] + $d)),
            'missing'      => fn() => $this->conversation(array_diff_key($this->fixtureData(), ['gifts' => 1])),
            'bad gift'     => fn() => $this->conversation($this->fixtureData(function (array $d) {
                $d['gifts'][3]['desired'] = 'eight';
                return $d;
            })),
            'tool error'   => fn() => [
                $this->sse(['jsonrpc' => '2.0', 'id' => 1, 'result' => $this->initializeResult()]),
                $this->accepted(),
                $this->sse(['jsonrpc' => '2.0', 'id' => 2, 'result' => ['content' => [], 'isError' => true]]),
            ],
        ];

        foreach ($failures as $label => $queue) {
            $this->now += RegistrySyncService::COOLDOWN + 1;
            $this->httpQueue = $queue();
            $result = $s['sync']->run($integration['id'], 'manual');

            $this->assertSame('error', $result['result'], $label);
            $this->assertSame($good, $s['store']->snapshot($integration), $label . ': snapshot kept');

            $status = $s['store']->status($integration['id']);
            $this->assertSame('error', $status['state'], $label);
            $this->assertSame($good['synced_at'], $status['last_success_at'], $label);
            $this->assertTrue(mb_strlen($status['last_error']['message']) <= 300, $label);
            $this->httpQueue = [];
        }

        // Guests still get the old gifts while it fails (4 of the 7 can be bought).
        $event = $this->eventWithIntegration($integration);
        $this->assertSame(4, count($s['service']->guestPayloadForEvent($event)['external_gifts']));
    }

    public function testAnEmptyListReplacesTheSnapshot(): void
    {
        $s           = $this->services();
        $integration = $this->integration();

        $this->queueGiftList();
        $s['sync']->run($integration['id'], 'scheduled');
        $this->now += RegistrySyncService::COOLDOWN + 1;
        $this->queueGiftList($this->fixtureData(fn(array $d) => ['gifts' => []] + $d));
        $this->assertSame('success', $s['sync']->run($integration['id'], 'scheduled')['result']);

        $snapshot = $s['store']->snapshot($integration);
        $this->assertSame([], $snapshot['gifts']);
        $this->assertSame(['added' => 0, 'removed' => 7, 'changed' => 0], $s['store']->status($integration['id'])['last_changes']);
    }

    public function testUpstreamChangesAreReflected(): void
    {
        $s           = $this->services();
        $integration = $this->integration();
        $event       = $this->eventWithIntegration($integration);

        $this->queueGiftList();
        $s['sync']->run($integration['id'], 'scheduled');
        $this->assertSame(3, $this->guestGift($s, $event, 9000002)['remaining']);

        // Someone bought two more towels, the mixer sold out on MyRegistry's side, and a new gift arrived.
        $this->now += HOUR_IN_SECONDS;
        $this->queueGiftList($this->fixtureData(function (array $d) {
            $d['gifts'][1]['received'] = 3;
            $d['gifts'][0]['received'] = 1;
            $d['gifts'][0]['isPurchased'] = true;
            $d['gifts'][] = ['giftId' => 9000008, 'title' => 'New Vase'] + $d['gifts'][6];
            $d['gifts'][7]['giftPurchaseUrl'] = 'https://www.myregistry.com/Visitors/Giftlist/PurchaseAssistant.aspx?registryId=7000001&giftId=9000008';
            return $d;
        }));
        $s['sync']->run($integration['id'], 'scheduled');

        $this->assertSame(1, $this->guestGift($s, $event, 9000002)['remaining']);
        $this->assertSame(null, $this->guestGift($s, $event, 9000001));
        $this->assertSame('New Vase', $this->guestGift($s, $event, 9000008)['title']);
        $this->assertSame(['added' => 1, 'removed' => 0, 'changed' => 2], $s['store']->status($integration['id'])['last_changes']);
    }

    public function testIntegrationsFailIndependently(): void
    {
        $s     = $this->services();
        $first = $this->integration();
        $other = $this->integration([], ['name' => 'Second', 'registry_url' => 'https://www.myregistry.com/wedding-registry/other/7000002']);

        $this->queueGiftList();
        $this->assertSame('success', $s['sync']->run($first['id'], 'scheduled')['result']);
        $this->httpQueue = [$this->response(503, '', ['Retry-After' => '60'])];
        $this->assertSame('error', $s['sync']->run($other['id'], 'scheduled')['result']);

        $this->assertSame('success', $s['store']->status($first['id'])['state']);
        $this->assertSame('error', $s['store']->status($other['id'])['state']);
        $this->assertSame(7, count($s['store']->snapshot($first)['gifts']));
        $this->assertSame(null, $s['store']->snapshot($other));
        // The second one's retry is its own.
        $this->assertSame(false, wp_next_scheduled(RegistryScheduler::HOOK_ONCE, [$first['id']]));
        $this->assertTrue(wp_next_scheduled(RegistryScheduler::HOOK_ONCE, [$other['id']]) !== false);
    }

    public function testARegistryChangeNeverShowsTheOldRegistrysGifts(): void
    {
        $s           = $this->services();
        $integration = $this->integration();
        $event       = $this->eventWithIntegration($integration);

        $this->queueGiftList();
        $s['sync']->run($integration['id'], 'scheduled');
        $this->assertSame(4, count($s['service']->guestPayloadForEvent($event)['external_gifts']));

        // Same integration, different registry: the stored snapshot no longer matches it.
        $current = $s['settings']->find($integration['id']);
        $changed = $s['settings']->save($integration['id'], ['registry_url' => 'https://www.myregistry.com/Visitors/?registryId=7000002'] + $current)['integration'];
        $this->assertSame(null, $s['store']->snapshot($changed));
        $payload = $s['service']->guestPayloadForEvent($event);
        $this->assertSame([], $payload['external_gifts']);
        $this->assertSame('unavailable', $payload['sources'][0]['state']);

        // And a response for the wrong registry is refused.
        $this->now += RegistrySyncService::COOLDOWN + 1;
        $this->queueGiftList();
        $this->assertSame(['result' => 'error', 'reason' => 'registry_mismatch'], $s['sync']->run($changed['id'], 'scheduled'));
    }

    public function testCooldownAndManualQueueing(): void
    {
        $s           = $this->services();
        $integration = $this->integration();

        $this->assertSame('queued', $s['sync']->queueManual($integration['id']));
        $this->assertSame('queued', $s['store']->status($integration['id'])['state']);
        $this->assertTrue(wp_next_scheduled(RegistryScheduler::HOOK_ONCE, [$integration['id']]) !== false);
        // Queueing makes no request; the cron job does.
        $this->assertSame([], $this->httpLog);

        $this->queueGiftList();
        $s['sync']->runOnce($integration['id']);
        $this->assertSame('manual', $s['store']->status($integration['id'])['last_trigger']);

        $this->assertSame('cooldown', $s['sync']->queueManual($integration['id']));
        $this->assertSame(['result' => 'skipped', 'reason' => 'cooldown'], $s['sync']->run($integration['id'], 'scheduled'));
        $this->assertSame(RegistrySyncService::COOLDOWN, $s['sync']->cooldownRemaining($integration['id']));

        $this->now += RegistrySyncService::COOLDOWN;
        $this->assertSame('queued', $s['sync']->queueManual($integration['id']));

        $s['settings']->setEnabled($integration['id'], false);
        $this->assertSame('disabled', $s['sync']->queueManual($integration['id']));
        $this->assertSame(['result' => 'skipped', 'reason' => 'disabled'], $s['sync']->run($integration['id'], 'scheduled'));
        $this->assertSame('not_found', $s['sync']->queueManual(999));
    }

    public function testRetryAfterAndBackoff(): void
    {
        $s           = $this->services();
        $integration = $this->integration();
        $id          = $integration['id'];

        $this->httpQueue = [$this->response(429, '', ['Retry-After' => '900'])];
        $s['sync']->run($id, 'scheduled');
        $status = $s['store']->status($id);
        $this->assertSame($this->now + 900, $status['not_before']);
        $this->assertSame($this->now + 900, $status['next_retry_at']);
        $this->assertSame('retry_after', $s['sync']->queueManual($id));
        $this->now += 300;
        $this->assertSame(['result' => 'skipped', 'reason' => 'retry_after'], $s['sync']->run($id, 'manual'));

        // Transient failures back off exponentially, capped, then stop retrying.
        $delays = [];
        for ($i = 0; $i < RegistrySyncService::MAX_RETRIES + 1; $i++) {
            $this->now += 2 * HOUR_IN_SECONDS;
            $this->httpQueue = [$this->response(500, '', [])];
            $s['sync']->run($id, 'retry');
            $status   = $s['store']->status($id);
            $delays[] = $status['next_retry_at'] > 0 ? $status['next_retry_at'] - $this->now : 0;
        }
        // Failure 2..6 (the 429 was the first).
        $this->assertSame([600, 1200, 2400, 3600, 0, 0], $delays);
        $this->assertSame(false, wp_next_scheduled(RegistryScheduler::HOOK_ONCE, [$id]));

        // A permanent failure isn't retried at all; success resets the count.
        $this->now += 2 * HOUR_IN_SECONDS;
        $this->queueGiftList();
        $s['sync']->run($id, 'retry');
        $this->assertSame(0, $s['store']->status($id)['consecutive_failures']);
        $this->now += 2 * HOUR_IN_SECONDS;
        $this->httpQueue = [$this->response(403, '', [])];
        $s['sync']->run($id, 'scheduled');
        $this->assertSame(0, $s['store']->status($id)['next_retry_at']);
        $this->assertSame('access_denied', $s['store']->status($id)['last_error']['code']);
    }

    public function testALateWorkerCannotOverwriteANewerSnapshot(): void
    {
        $s           = $this->services();
        $integration = $this->integration();
        $id          = $integration['id'];
        $late        = $this->services();
        $newer       = $this->fixtureData(function (array $d) {
            $d['gifts'][6]['title'] = 'Newer data';
            return $d;
        });

        // Worker A stalls past its lease while fetching; worker B takes over and finishes first.
        $this->httpQueue = [
            $this->sse(['jsonrpc' => '2.0', 'id' => 1, 'result' => $this->initializeResult()]),
            $this->accepted(),
            function () use ($late, $id, $newer) {
                $this->now += RegistrySyncService::LEASE_TTL + 1;
                $this->queueGiftList($newer);
                $inner = array_splice($this->httpQueue, 0);
                $this->httpQueue = $inner;
                $this->assertSame('success', $late['sync']->run($id, 'manual')['result'], 'worker B');

                return $this->sse(['jsonrpc' => '2.0', 'id' => 2, 'result' => $this->toolResult($this->fixtureData())]);
            },
        ];

        $result = $s['sync']->run($id, 'scheduled');

        $this->assertSame(['result' => 'error', 'reason' => 'write_superseded'], $result);
        $snapshot = $s['store']->snapshot($integration);
        $this->assertSame('Newer data', $snapshot['gifts'][6]['title']);
        $this->assertSame(2, (int) get_option(RegistryStore::SNAPSHOT_PREFIX . $id)['generation']);
        // A's failure didn't overwrite B's status either.
        $this->assertSame('success', $s['store']->status($id)['state']);
        $this->assertSame(false, (new RegistrySyncLock(fn() => $this->now))->isHeld('i' . $id));
    }

    public function testALeaseIsExclusiveExpiresAndIsReleasedOnlyByItsOwner(): void
    {
        $lock  = new RegistrySyncLock(fn() => $this->now);
        $first = $lock->acquire('unit', 60);

        $this->assertTrue($first !== null);
        $this->assertSame(null, $lock->acquire('unit', 60));
        $this->assertTrue($lock->isHeld('unit'));

        $this->now += 61;
        $second = $lock->acquire('unit', 60);
        $this->assertTrue($second !== null, 'expired lease recovered');
        $this->assertSame($first['gen'] + 1, $second['gen']);

        // The old owner can no longer release or write.
        $this->assertFalse($lock->release($first));
        $this->assertFalse($lock->owns($first));
        $this->assertFalse($lock->guardedWrite($first, 'eim_registry_test_target', ['x' => 1]));
        $this->assertTrue($lock->guardedWrite($second, 'eim_registry_test_target', ['x' => 2]));
        $this->assertSame(['x' => 2, 'generation' => $second['gen']], get_option('eim_registry_test_target'));

        $this->assertTrue($lock->release($second));
        $this->assertFalse($lock->isHeld('unit'));
        $third = $lock->acquire('unit', 60);
        $this->assertSame($second['gen'] + 1, $third['gen']);

        // A value written by a newer generation is never replaced by an older lease.
        update_option('eim_registry_test_target', ['x' => 9, 'generation' => 99], false);
        $this->assertFalse($lock->guardedWrite($third, 'eim_registry_test_target', ['x' => 3]));
        $lock->release($third);
        $lock->forget('unit');
    }

    public function testRunningIsSkippedWhileAnotherWorkerHoldsTheLease(): void
    {
        $s           = $this->services();
        $integration = $this->integration();
        $lease       = $s['lock']->acquire('i' . $integration['id'], 60);

        $this->assertSame(['result' => 'skipped', 'reason' => 'running'], $s['sync']->run($integration['id'], 'manual'));
        $this->assertSame('running', $s['sync']->queueManual($integration['id']));
        $this->assertSame([], $this->httpLog);
        $s['lock']->release($lease);
    }

    public function testSchedulesAreKeptToOnePerIntegration(): void
    {
        $s           = $this->services();
        $integration = $this->integration();
        $id          = $integration['id'];
        $periodic    = fn(): array => array_values(array_filter($this->registryCronEvents(), static fn(array $e): bool => $e['hook'] === RegistryScheduler::HOOK_PERIODIC));

        $s['scheduler']->ensure($integration);
        $s['scheduler']->ensure($integration);
        $this->assertSame(1, count($periodic()));
        $this->assertSame('hourly', $periodic()[0]['schedule']);
        $this->assertSame([$id], $periodic()[0]['args']);

        // A duplicate that slipped in is collapsed.
        wp_schedule_event(time() + 5000, 'hourly', RegistryScheduler::HOOK_PERIODIC, [$id]);
        $this->assertSame(2, count($periodic()));
        $s['scheduler']->ensure($integration);
        $this->assertSame(1, count($periodic()));

        // A new interval reschedules.
        $changed = $s['settings']->save($id, ['interval' => RegistrySettings::INTERVAL_30_MIN] + $integration)['integration'];
        $s['scheduler']->reconcile();
        $this->assertSame([RegistryScheduler::SCHEDULE_30], array_column($periodic(), 'schedule'));
        $this->assertSame(1800, wp_get_schedules()[RegistryScheduler::SCHEDULE_30]['interval'] ?? null);

        // Disabling and deleting remove it; reconciling makes no request.
        $s['settings']->setEnabled($id, false);
        $s['scheduler']->reconcile();
        $this->assertSame([], $periodic());
        $s['settings']->setEnabled($id, true);
        $s['scheduler']->reconcile();
        $this->assertSame(1, count($periodic()));
        $s['settings']->delete($id);
        $s['scheduler']->reconcile();
        $this->assertSame([], $periodic());
        $this->assertSame([], $this->httpLog);
        unset($changed);
    }

    public function testIntegrationsAreStaggered(): void
    {
        $scheduler = $this->services()['scheduler'];

        $this->assertSame(120, $scheduler->stagger(1, RegistrySettings::INTERVAL_HOURLY));
        $this->assertSame(120 + 420, $scheduler->stagger(2, RegistrySettings::INTERVAL_HOURLY));
        $this->assertTrue($scheduler->stagger(9, RegistrySettings::INTERVAL_30_MIN) < 120 + 1800);
    }

    public function testUpgradeReconcilesOnceWithoutNetworkCalls(): void
    {
        $s = $this->services();
        $this->integration();
        delete_option(RegistryScheduler::VERSION_OPTION);

        $s['scheduler']->maybeReconcileAfterUpgrade();
        $this->assertSame(1, count($this->registryCronEvents()));
        $this->assertSame(EIM_VERSION, get_option(RegistryScheduler::VERSION_OPTION));

        RegistryScheduler::clearAll();
        $s['scheduler']->maybeReconcileAfterUpgrade();
        $this->assertSame(0, count($this->registryCronEvents()), 'only after a version change');
        $this->assertSame([], $this->httpLog);
    }

    public function testDeactivationClearsCronButKeepsData(): void
    {
        $s           = $this->services();
        $integration = $this->integration();
        $this->queueGiftList();
        $s['sync']->run($integration['id'], 'scheduled');
        Plugin::activateRegistrySchedules();
        $this->assertSame(1, count($this->registryCronEvents()));

        Plugin::deactivateRegistrySchedules();

        $this->assertSame([], $this->registryCronEvents());
        $this->assertTrue($s['settings']->find($integration['id']) !== null);
        $this->assertSame(7, count($s['store']->snapshot($integration)['gifts']));

        Plugin::activateRegistrySchedules();
        $this->assertSame(1, count($this->registryCronEvents()), 'reactivation reschedules');
    }

    public function testUninstallRemovesOnlyRegistryData(): void
    {
        $s           = $this->services();
        $integration = $this->integration();
        $this->queueGiftList();
        $s['sync']->run($integration['id'], 'scheduled');
        $s['store']->saveMetadata(self::REGISTRY_ID, 9000001, 'Note', []);
        $s['scheduler']->reconcile();
        $dbVersion = get_option('eim_db_version');

        if (!defined('WP_UNINSTALL_PLUGIN')) {
            define('WP_UNINSTALL_PLUGIN', 'events-invite-manager/events-invite-manager.php');
        }
        include dirname(__DIR__) . '/uninstall.php';

        $this->assertSame([], $this->registryOptionNames());
        $this->assertSame([], $this->registryCronEvents());
        $this->assertSame($dbVersion, get_option('eim_db_version'));
    }

    public function testMetadataSurvivesSyncsAndExpiresAfterRetention(): void
    {
        $s           = $this->services();
        $integration = $this->integration();
        $event       = $this->eventWithIntegration($integration);

        $this->queueGiftList();
        $s['sync']->run($integration['id'], 'scheduled');
        $s['store']->saveMetadata(self::REGISTRY_ID, 9000007, 'For the honeymoon <script>x</script>', []);

        $this->now += HOUR_IN_SECONDS;
        $this->queueGiftList();
        $s['sync']->run($integration['id'], 'scheduled');
        // Stored as plain text: tags (and script contents) are removed.
        $this->assertSame('For the honeymoon', $s['store']->metadata(self::REGISTRY_ID)[9000007]['description']);
        $this->assertSame('For the honeymoon', $this->guestGift($s, $event, 9000007)['description']);

        // Gone from MyRegistry: kept (marked absent) in case it comes back.
        $without = fn() => $this->fixtureData(function (array $d) {
            array_pop($d['gifts']);
            return $d;
        });
        $this->now += HOUR_IN_SECONDS;
        $this->queueGiftList($without());
        $s['sync']->run($integration['id'], 'scheduled');
        $meta = $s['store']->metadata(self::REGISTRY_ID)[9000007];
        $this->assertSame($this->now, $meta['absent_since']);

        $this->now += HOUR_IN_SECONDS;
        $this->queueGiftList();
        $s['sync']->run($integration['id'], 'scheduled');
        $this->assertSame(0, $s['store']->metadata(self::REGISTRY_ID)[9000007]['absent_since'], 'back again');

        $this->now += HOUR_IN_SECONDS;
        $this->queueGiftList($without());
        $s['sync']->run($integration['id'], 'scheduled');
        $this->now += (RegistryStore::METADATA_RETENTION_DAYS + 1) * DAY_IN_SECONDS;
        $this->queueGiftList($without());
        $s['sync']->run($integration['id'], 'scheduled');
        $this->assertFalse(isset($s['store']->metadata(self::REGISTRY_ID)[9000007]), 'purged after retention');
    }

    public function testDisplayStatusCorrectsStaleStates(): void
    {
        $s           = $this->services();
        $integration = $this->integration();
        $id          = $integration['id'];

        $s['store']->updateStatus($id, ['state' => 'running', 'last_attempt_at' => $this->now]);
        $this->assertSame('interrupted', $s['sync']->displayStatus($id)['state']);

        $s['store']->updateStatus($id, ['state' => 'queued', 'queued_at' => $this->now - RegistrySyncService::QUEUE_STALE - 1]);
        $this->assertSame('queued_waiting', $s['sync']->displayStatus($id)['state']);
    }

    // ── Helpers ──────────────────────────────────────────────────────────────

    private function conversation(array $data): array
    {
        return [
            $this->sse(['jsonrpc' => '2.0', 'id' => 1, 'result' => $this->initializeResult()]),
            $this->accepted(),
            $this->sse(['jsonrpc' => '2.0', 'id' => 2, 'result' => $this->toolResult($data)]),
        ];
    }

    private function eventWithIntegration(array $integration): Event
    {
        $f = $this->fx->family(['children' => 0]);
        (new RegistrySettings())->setEventAssignments($f['parent'], [$integration['id']]);

        return Event::find($f['parent']);
    }

    private function guestGift(array $s, Event $event, int $giftId): ?array
    {
        foreach ($s['service']->guestPayloadForEvent($event)['external_gifts'] as $gift) {
            if ($gift['gift_id'] === $giftId) {
                return $gift;
            }
        }

        return null;
    }
}
