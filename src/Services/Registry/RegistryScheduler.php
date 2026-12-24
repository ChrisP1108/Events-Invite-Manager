<?php

declare(strict_types=1);

namespace EventsInviteManager\Services\Registry;

if (!defined('ABSPATH')) exit;

/**
 * WP-Cron scheduling for registry syncs, separate from the daily QR cleanup.
 *
 *   eim_registry_sync       recurring, one event per enabled integration (args [id]),
 *                           hourly or every 30 minutes
 *   eim_registry_sync_once  single event (args [id]) for a queued manual sync or a retry
 *
 * reconcile() makes the schedule match the configuration: one recurring
 * event per enabled integration at its interval, none for disabled or
 * removed ones, duplicates collapsed. It never makes network requests. It
 * runs on activation, after a plugin version change (once, on the next
 * request) and whenever an integration is saved, enabled, disabled or removed.
 *
 * First runs are staggered by integration ID so several registries don't
 * sync in the same minute. WP-Cron only runs when the site gets a request
 * (or a real cron job calls wp-cron.php), so on a quiet site syncs happen
 * later than scheduled unless the host triggers WP-Cron regularly.
 */
class RegistryScheduler
{
    public const HOOK_PERIODIC  = 'eim_registry_sync';
    public const HOOK_ONCE      = 'eim_registry_sync_once';
    public const SCHEDULE_30    = 'eim_registry_thirty_minutes';
    public const VERSION_OPTION = 'eim_registry_scheduler_version';

    private RegistrySettings $settings;

    public function __construct(RegistrySettings $settings)
    {
        $this->settings = $settings;
    }

    /** Hooked into cron_schedules. */
    public static function addSchedules(array $schedules): array
    {
        $schedules[self::SCHEDULE_30] ??= ['interval' => 30 * MINUTE_IN_SECONDS, 'display' => 'Every 30 minutes (Events Invite Manager registry sync)'];

        return $schedules;
    }

    public static function recurrenceFor(string $interval): string
    {
        return $interval === RegistrySettings::INTERVAL_30_MIN ? self::SCHEDULE_30 : 'hourly';
    }

    /** Reconciles once per plugin version; called on every load but only acts after an upgrade. */
    public function maybeReconcileAfterUpgrade(): void
    {
        $version = defined('EIM_VERSION') ? EIM_VERSION : '0';

        if (get_option(self::VERSION_OPTION) === $version) {
            return;
        }

        $this->reconcile();
        update_option(self::VERSION_OPTION, $version, false);
    }

    public function reconcile(): void
    {
        $enabled = $this->settings->enabled();

        // Remove events for integrations that are gone or disabled.
        foreach ($this->events() as $event) {
            $id = $event['id'];
            if (!isset($enabled[$id])) {
                wp_unschedule_event($event['timestamp'], $event['hook'], [$id]);
            }
        }

        foreach ($enabled as $integration) {
            $this->ensure($integration);
        }
    }

    /** Ensures exactly one recurring event at the integration's interval. */
    public function ensure(array $integration): void
    {
        $id         = (int) $integration['id'];
        $recurrence = self::recurrenceFor($integration['interval']);
        $existing   = array_values(array_filter(
            $this->events(),
            static fn(array $e): bool => $e['hook'] === self::HOOK_PERIODIC && $e['id'] === $id
        ));

        if (count($existing) === 1 && $existing[0]['schedule'] === $recurrence) {
            return;
        }

        wp_clear_scheduled_hook(self::HOOK_PERIODIC, [$id]);
        wp_schedule_event(time() + $this->stagger($id, $integration['interval']), $recurrence, self::HOOK_PERIODIC, [$id]);
    }

    /** Removes an integration's recurring and one-off events. */
    public function clearIntegration(int $id): void
    {
        wp_clear_scheduled_hook(self::HOOK_PERIODIC, [$id]);
        wp_clear_scheduled_hook(self::HOOK_ONCE, [$id]);
    }

    /** Removes every registry event (deactivation, uninstall). */
    public static function clearAll(): void
    {
        wp_unschedule_hook(self::HOOK_PERIODIC);
        wp_unschedule_hook(self::HOOK_ONCE);
    }

    /** Queues a one-off sync now, replacing any pending retry. */
    public function queueNow(int $id): bool
    {
        wp_clear_scheduled_hook(self::HOOK_ONCE, [$id]);

        return wp_schedule_single_event(time(), self::HOOK_ONCE, [$id]) === true;
    }

    public function scheduleRetry(int $id, int $timestamp): bool
    {
        wp_clear_scheduled_hook(self::HOOK_ONCE, [$id]);

        return wp_schedule_single_event($timestamp, self::HOOK_ONCE, [$id]) === true;
    }

    public function clearRetry(int $id): void
    {
        wp_clear_scheduled_hook(self::HOOK_ONCE, [$id]);
    }

    /** Next time WP-Cron will try this integration (recurring or one-off), or null. */
    public function nextRun(int $id): ?int
    {
        $times = array_filter([
            wp_next_scheduled(self::HOOK_PERIODIC, [$id]),
            wp_next_scheduled(self::HOOK_ONCE, [$id]),
        ]);

        return $times === [] ? null : (int) min($times);
    }

    /** Seconds after now for an integration's first run: spreads integrations across the interval. */
    public function stagger(int $id, string $interval): int
    {
        $seconds = RegistrySettings::INTERVALS[$interval] ?? HOUR_IN_SECONDS;

        return 2 * MINUTE_IN_SECONDS + ((max(1, $id) - 1) * 7 * MINUTE_IN_SECONDS) % $seconds;
    }

    /**
     * Every registry event in the cron array.
     *
     * @return array<int, array{hook: string, id: int, timestamp: int, schedule: string|false}>
     */
    public function events(): array
    {
        $out = [];

        foreach ((array) _get_cron_array() as $timestamp => $hooks) {
            foreach ([self::HOOK_PERIODIC, self::HOOK_ONCE] as $hook) {
                foreach ((array) ($hooks[$hook] ?? []) as $event) {
                    $args = (array) ($event['args'] ?? []);
                    $out[] = [
                        'hook'      => $hook,
                        'id'        => (int) ($args[0] ?? 0),
                        'timestamp' => (int) $timestamp,
                        'schedule'  => $event['schedule'] ?? false,
                    ];
                }
            }
        }

        return $out;
    }
}
