<?php

declare(strict_types=1);

namespace EventsInviteManager\Services\Registry;

if (!defined('ABSPATH')) exit;

/**
 * Synchronises one MyRegistry integration at a time.
 *
 * A run takes the integration's database lease, fetches the full gift list,
 * validates all of it, and only then publishes the new snapshot through the
 * lease's guarded write. Any failure — transport, HTTP, JSON-RPC, tool,
 * validation or the write itself — leaves the previous snapshot in place and
 * records bounded diagnostics. Integrations never share state, so one failing
 * registry doesn't affect another.
 *
 * Scheduled, retry and manual runs share the same operation and protections:
 *
 *   - COOLDOWN seconds between attempts (manual requests are refused inside
 *     it; scheduled and retry runs skip);
 *   - a server Retry-After is honoured by every trigger;
 *   - transient failures are retried with exponential backoff (5 min, 10, 20,
 *     40, then 60 min cap; at most MAX_RETRIES in a row) via a one-off cron
 *     event, never by sleeping in a request; the recurring schedule continues.
 *
 * Guests never trigger a run: guest reads only use stored snapshots.
 */
class RegistrySyncService
{
    public const COOLDOWN         = 120;
    public const LEASE_TTL        = 120;   // longer than the client's 40 s budget
    public const MAX_RETRIES      = 5;
    public const RETRY_BASE       = 300;
    public const RETRY_MAX        = HOUR_IN_SECONDS;
    public const RETRY_AFTER_MAX  = 6 * HOUR_IN_SECONDS;
    public const QUEUE_STALE      = 15 * MINUTE_IN_SECONDS;

    private RegistrySettings $settings;
    private RegistryStore $store;
    private RegistrySyncLock $lock;
    private MyRegistryClient $client;
    private RegistryNormalizer $normalizer;
    private RegistryScheduler $scheduler;

    /** @var callable(): int */
    private $clock;

    public function __construct(
        RegistrySettings $settings,
        RegistryStore $store,
        RegistrySyncLock $lock,
        RegistryScheduler $scheduler,
        ?MyRegistryClient $client = null,
        ?RegistryNormalizer $normalizer = null,
        ?callable $clock = null
    ) {
        $this->settings   = $settings;
        $this->store      = $store;
        $this->lock       = $lock;
        $this->scheduler  = $scheduler;
        $this->client     = $client ?? new MyRegistryClient();
        $this->normalizer = $normalizer ?? new RegistryNormalizer();
        $this->clock      = $clock ?? static fn(): int => time();
    }

    /** Hooked into eim_registry_sync. */
    public function runScheduled(mixed $id = 0): void
    {
        $this->run((int) $id, 'scheduled');
    }

    /** Hooked into eim_registry_sync_once: a queued manual sync or a retry. */
    public function runOnce(mixed $id = 0): void
    {
        $status = $this->store->status((int) $id);
        $this->run((int) $id, (int) $status['queued_at'] > 0 ? 'manual' : 'retry');
    }

    /**
     * Runs one sync.
     *
     * @param string $trigger scheduled | retry | manual
     * @return array{result: string, reason: string} result is success, error or skipped.
     */
    public function run(int $integrationId, string $trigger): array
    {
        $integration = $this->settings->find($integrationId);

        if ($integration === null || !$integration['enabled']) {
            return ['result' => 'skipped', 'reason' => 'disabled'];
        }

        $now    = ($this->clock)();
        $status = $this->store->status($integrationId);

        if ($now < (int) $status['not_before']) {
            return ['result' => 'skipped', 'reason' => 'retry_after'];
        }
        if ($trigger !== 'manual' && $now - (int) $status['last_attempt_at'] < self::COOLDOWN) {
            return ['result' => 'skipped', 'reason' => 'cooldown'];
        }
        if ($trigger === 'scheduled' && (int) $status['next_retry_at'] > $now) {
            return ['result' => 'skipped', 'reason' => 'retry_pending'];
        }

        $lease = $this->lock->acquire('i' . $integrationId, self::LEASE_TTL);
        if ($lease === null) {
            return ['result' => 'skipped', 'reason' => 'running'];
        }

        $started = microtime(true);

        try {
            $this->store->updateStatus($integrationId, [
                'state'           => 'running',
                'last_attempt_at' => $now,
                'last_trigger'    => $trigger,
                'queued_at'       => 0,
            ]);

            $data       = $this->client->fetchGiftList($integration['registry_id']);
            $normalized = $this->normalizer->normalize($data, $integration['registry_id']);
            $previous   = $this->store->snapshot($integration);
            $finishedAt = ($this->clock)();

            $snapshot = [
                'schema_version' => RegistryNormalizer::SCHEMA_VERSION,
                'integration_id' => $integrationId,
                'registry_id'    => $integration['registry_id'],
                'synced_at'      => $finishedAt,
                'totals'         => $normalized['totals'],
                'unsupported'    => $normalized['unsupported'],
                'gifts'          => $normalized['gifts'],
            ];

            if (!$this->lock->guardedWrite($lease, $this->store->snapshotOptionName($integrationId), $snapshot)) {
                throw new RegistryFetchException('write_superseded', 'The snapshot was not saved because a newer sync took over.');
            }

            $this->store->reconcileMetadata($integration['registry_id'], array_column($normalized['gifts'], 'gift_id'), $finishedAt);
            $this->scheduler->clearRetry($integrationId);

            $this->writeStatus($lease, $integrationId, [
                'state'                => 'success',
                'last_success_at'      => $finishedAt,
                'last_finished_at'     => $finishedAt,
                'last_duration_ms'     => (int) round((microtime(true) - $started) * 1000),
                'last_error'           => null,
                'consecutive_failures' => 0,
                'next_retry_at'        => 0,
                'not_before'           => 0,
                'warnings'             => self::warnings($normalized),
                'last_changes'         => self::changes($previous['gifts'] ?? null, $normalized['gifts']),
            ]);

            return ['result' => 'success', 'reason' => ''];
        } catch (RegistryFetchException $e) {
            $this->recordFailure($lease, $integrationId, $status, $e, $started);

            return ['result' => 'error', 'reason' => $e->errorCode];
        } catch (\Throwable $e) {
            // Unexpected: keep the snapshot; record a generic message only.
            error_log('[Events Invite Manager] Registry sync failed for integration ' . $integrationId . ': ' . get_class($e));
            $this->recordFailure($lease, $integrationId, $status, new RegistryFetchException('internal_error', 'An unexpected error stopped the sync.', true), $started);

            return ['result' => 'error', 'reason' => 'internal_error'];
        } finally {
            $this->lock->release($lease);
        }
    }

    /**
     * Queues a manual sync (an authenticated admin POST calls this).
     *
     * @return string queued | not_found | disabled | running | cooldown | retry_after
     */
    public function queueManual(int $integrationId): string
    {
        $integration = $this->settings->find($integrationId);

        if ($integration === null) {
            return 'not_found';
        }
        if (!$integration['enabled']) {
            return 'disabled';
        }

        $now    = ($this->clock)();
        $status = $this->store->status($integrationId);

        if ($this->lock->isHeld('i' . $integrationId)) {
            return 'running';
        }
        if ($now < (int) $status['not_before']) {
            return 'retry_after';
        }
        if ($now - (int) $status['last_attempt_at'] < self::COOLDOWN) {
            return 'cooldown';
        }

        $this->store->updateStatus($integrationId, ['state' => 'queued', 'queued_at' => $now]);
        $this->scheduler->queueNow($integrationId);

        // Ask WordPress to run due cron events now (non-blocking loopback).
        if (apply_filters('eim_registry_spawn_cron', true) && function_exists('spawn_cron')) {
            spawn_cron();
        }

        return 'queued';
    }

    /** Seconds until a manual sync may be queued again (0 when allowed now). */
    public function cooldownRemaining(int $integrationId): int
    {
        $status = $this->store->status($integrationId);
        $now    = ($this->clock)();

        return max(0, (int) $status['last_attempt_at'] + self::COOLDOWN - $now, (int) $status['not_before'] - $now);
    }

    /**
     * The state to show administrators, correcting stale "queued"/"running" values.
     *
     * @return array<string,mixed>
     */
    public function displayStatus(int $integrationId): array
    {
        $status = $this->store->status($integrationId);
        $now    = ($this->clock)();

        if ($status['state'] === 'running' && !$this->lock->isHeld('i' . $integrationId)) {
            $status['state'] = $status['last_error'] !== null && (int) ($status['last_error']['at'] ?? 0) >= (int) $status['last_attempt_at'] ? 'error' : 'interrupted';
        }
        if ($status['state'] === 'queued' && $now - (int) $status['queued_at'] > self::QUEUE_STALE) {
            $status['state'] = 'queued_waiting';
        }

        $status['next_run_at'] = $this->scheduler->nextRun($integrationId);

        return $status;
    }

    // ── Internals ────────────────────────────────────────────────────────────

    private function recordFailure(array $lease, int $integrationId, array $before, RegistryFetchException $e, float $started): void
    {
        $now      = ($this->clock)();
        $failures = (int) $before['consecutive_failures'] + 1;
        $notBefore = $e->retryAfter !== null ? $now + min(max($e->retryAfter, 0), self::RETRY_AFTER_MAX) : 0;
        $retryAt  = 0;

        if ($e->transient && $failures <= self::MAX_RETRIES) {
            $delay   = min(self::RETRY_BASE * (2 ** ($failures - 1)), self::RETRY_MAX);
            $retryAt = max($now + $delay, $notBefore);
            if ($this->lock->owns($lease)) {
                $this->scheduler->scheduleRetry($integrationId, $retryAt);
            }
        } elseif ($this->lock->owns($lease)) {
            // Permanent, or out of retries: no stale retry is left waiting. The schedule takes over.
            $this->scheduler->clearRetry($integrationId);
        }

        $this->writeStatus($lease, $integrationId, [
            'state'                => 'error',
            'last_finished_at'     => $now,
            'last_duration_ms'     => (int) round((microtime(true) - $started) * 1000),
            'last_error'           => [
                'code'        => $e->errorCode,
                'message'     => $e->getMessage(),
                'at'          => $now,
                'http_status' => $e->httpStatus,
                'transient'   => $e->transient,
            ],
            'consecutive_failures' => $failures,
            'next_retry_at'        => $retryAt,
            'not_before'           => $notBefore,
        ]);
    }

    /** Status is only written while this worker still owns the lease, so a late worker can't overwrite newer diagnostics. */
    private function writeStatus(array $lease, int $integrationId, array $changes): void
    {
        if ($this->lock->owns($lease)) {
            $this->store->updateStatus($integrationId, $changes);
        }
    }

    /** @return string[] */
    private static function warnings(array $normalized): array
    {
        $warnings = [];
        $cash     = $normalized['unsupported']['cash_gifts'];
        $links    = $normalized['unsupported']['linked_registries'];
        $review   = $normalized['totals']['products_needs_review'];

        if ($cash > 0) {
            $warnings[] = sprintf('%d cash gift(s) on the registry are not shown on the site.', $cash);
        }
        if ($links > 0) {
            $warnings[] = sprintf('%d linked registr%s on MyRegistry are not shown on the site.', $links, $links === 1 ? 'y' : 'ies');
        }
        if ($review > 0) {
            $warnings[] = sprintf('%d product(s) have inconsistent purchase data or links and are hidden from guests until MyRegistry corrects them.', $review);
        }

        return $warnings;
    }

    /**
     * @param array<int, array<string,mixed>>|null $before
     * @param array<int, array<string,mixed>>      $after
     * @return array{added: int, removed: int, changed: int}|null
     */
    private static function changes(?array $before, array $after): ?array
    {
        if ($before === null) {
            return null;
        }

        $old     = array_column($before, null, 'gift_id');
        $new     = array_column($after, null, 'gift_id');
        $changed = 0;

        foreach (array_intersect_key($new, $old) as $id => $gift) {
            foreach (['price_minor', 'desired', 'received', 'status', 'title', 'is_unavailable'] as $field) {
                if (($old[$id][$field] ?? null) !== ($gift[$field] ?? null)) {
                    $changed++;
                    break;
                }
            }
        }

        return [
            'added'   => count(array_diff_key($new, $old)),
            'removed' => count(array_diff_key($old, $new)),
            'changed' => $changed,
        ];
    }
}
