<?php

declare(strict_types=1);

namespace EventsInviteManager\Services\Registry;

if (!defined('ABSPATH')) exit;

/**
 * MyRegistry integration configuration, kept in two small non-autoloaded
 * options (no custom table):
 *
 *   eim_registry_integrations    { next_id, integrations: { id: config } }
 *   eim_registry_event_settings  { event_id: { include_local: bool } }
 *
 * An integration's event assignments live on the integration (`event_ids`),
 * so one integration can serve many events and an event can have many
 * integrations. Registry IDs are unique across integrations: a second
 * integration for the same registry is refused, and the existing one is
 * assigned to more events instead.
 *
 * Local gifts: events without an enabled integration keep showing their
 * local gifts exactly as before. Once an event has an enabled integration,
 * its local gifts are shown to guests only when "include local gifts" is
 * switched on for that event, so turning on MyRegistry never silently lists
 * the same products twice.
 */
class RegistrySettings
{
    public const OPTION_INTEGRATIONS   = 'eim_registry_integrations';
    public const OPTION_EVENT_SETTINGS = 'eim_registry_event_settings';

    public const INTERVAL_HOURLY = 'hourly';
    public const INTERVAL_30_MIN = 'thirty_minutes';

    public const INTERVALS = [
        self::INTERVAL_HOURLY => HOUR_IN_SECONDS,
        self::INTERVAL_30_MIN => 30 * MINUTE_IN_SECONDS,
    ];

    public const NAME_MAX = 100;

    /** @return array<int, array<string,mixed>> Integrations keyed by ID, in ID order. */
    public function all(): array
    {
        $stored = $this->load()['integrations'];
        ksort($stored);

        return $stored;
    }

    /** @return array<int, array<string,mixed>> */
    public function enabled(): array
    {
        return array_filter($this->all(), static fn(array $i): bool => $i['enabled']);
    }

    /** @return array<string,mixed>|null */
    public function find(int $id): ?array
    {
        return $this->all()[$id] ?? null;
    }

    /** @return array<string,mixed>|null */
    public function findByRegistryId(int $registryId): ?array
    {
        foreach ($this->all() as $integration) {
            if ($integration['registry_id'] === $registryId) {
                return $integration;
            }
        }

        return null;
    }

    /**
     * Enabled integrations assigned to an event.
     *
     * @return array<int, array<string,mixed>>
     */
    public function enabledForEvent(int $eventId): array
    {
        return array_filter($this->enabled(), static fn(array $i): bool => in_array($eventId, $i['event_ids'], true));
    }

    /** @return array<int, array<string,mixed>> All integrations (enabled or not) assigned to an event. */
    public function assignedToEvent(int $eventId): array
    {
        return array_filter($this->all(), static fn(array $i): bool => in_array($eventId, $i['event_ids'], true));
    }

    /**
     * Validates and saves an integration (new when $id is 0).
     *
     * @param array{name?: mixed, registry_url?: mixed, enabled?: mixed, interval?: mixed, event_ids?: mixed} $input
     * @return array{integration: ?array<string,mixed>, error: ?string, previous: ?array<string,mixed>}
     *         error is one of: registry_name_required, registry_url_invalid, registry_duplicate, registry_not_found.
     */
    public function save(int $id, array $input): array
    {
        $state    = $this->load();
        $previous = $id > 0 ? ($state['integrations'][$id] ?? null) : null;

        if ($id > 0 && $previous === null) {
            return ['integration' => null, 'error' => 'registry_not_found', 'previous' => null];
        }

        $name = mb_substr(trim(sanitize_text_field((string) ($input['name'] ?? ''))), 0, self::NAME_MAX);
        if ($name === '') {
            return ['integration' => null, 'error' => 'registry_name_required', 'previous' => $previous];
        }

        $parsed = self::parseRegistryUrl((string) ($input['registry_url'] ?? ''));
        if ($parsed === null) {
            return ['integration' => null, 'error' => 'registry_url_invalid', 'previous' => $previous];
        }

        foreach ($state['integrations'] as $other) {
            if ($other['id'] !== $id && $other['registry_id'] === $parsed['registry_id']) {
                return ['integration' => null, 'error' => 'registry_duplicate', 'previous' => $previous];
            }
        }

        $interval = (string) ($input['interval'] ?? self::INTERVAL_HOURLY);
        $now      = gmdate('Y-m-d H:i:s');

        if ($id === 0) {
            $id = $state['next_id'];
            $state['next_id']++;
        }

        $integration = [
            'id'           => $id,
            'name'         => $name,
            'registry_url' => $parsed['url'],
            'registry_id'  => $parsed['registry_id'],
            'enabled'      => !empty($input['enabled']),
            'interval'     => isset(self::INTERVALS[$interval]) ? $interval : self::INTERVAL_HOURLY,
            'event_ids'    => self::eventIds($input['event_ids'] ?? []),
            'created_at'   => $previous['created_at'] ?? $now,
            'updated_at'   => $now,
        ];

        $state['integrations'][$id] = $integration;
        $this->store($state);

        return ['integration' => $integration, 'error' => null, 'previous' => $previous];
    }

    public function setEnabled(int $id, bool $enabled): ?array
    {
        $state = $this->load();
        if (!isset($state['integrations'][$id])) {
            return null;
        }

        $state['integrations'][$id]['enabled']    = $enabled;
        $state['integrations'][$id]['updated_at'] = gmdate('Y-m-d H:i:s');
        $this->store($state);

        return $state['integrations'][$id];
    }

    public function delete(int $id): ?array
    {
        $state   = $this->load();
        $removed = $state['integrations'][$id] ?? null;

        if ($removed !== null) {
            unset($state['integrations'][$id]);
            $this->store($state);
        }

        return $removed;
    }

    /**
     * Sets exactly which integrations an event is assigned to (from the
     * event's Gifts & Registry tab), leaving other events untouched.
     *
     * @param int[] $integrationIds
     */
    public function setEventAssignments(int $eventId, array $integrationIds): void
    {
        $state  = $this->load();
        $wanted = array_flip(array_map('intval', $integrationIds));

        foreach ($state['integrations'] as $id => $integration) {
            $ids = array_values(array_diff($integration['event_ids'], [$eventId]));
            if (isset($wanted[$id])) {
                $ids[] = $eventId;
                sort($ids);
            }
            $state['integrations'][$id]['event_ids'] = $ids;
        }

        $this->store($state);
    }

    /** Whether an event with an enabled integration also lists its local gifts. */
    public function includeLocalGifts(int $eventId): bool
    {
        if ($this->enabledForEvent($eventId) === []) {
            return true; // unchanged behaviour for events without integrations
        }

        $settings = get_option(self::OPTION_EVENT_SETTINGS, []);

        return is_array($settings) && !empty($settings[$eventId]['include_local']);
    }

    /** The stored switch, regardless of whether the event has integrations. */
    public function includeLocalSetting(int $eventId): bool
    {
        $settings = get_option(self::OPTION_EVENT_SETTINGS, []);

        return is_array($settings) && !empty($settings[$eventId]['include_local']);
    }

    public function setIncludeLocal(int $eventId, bool $include): void
    {
        $settings = get_option(self::OPTION_EVENT_SETTINGS, []);
        $settings = is_array($settings) ? $settings : [];

        if ($include) {
            $settings[$eventId] = ['include_local' => true];
        } else {
            unset($settings[$eventId]);
        }

        update_option(self::OPTION_EVENT_SETTINGS, $settings, false);
    }

    public function intervalSeconds(array $integration): int
    {
        return self::INTERVALS[$integration['interval']] ?? HOUR_IN_SECONDS;
    }

    /**
     * Derives the numeric registry ID from a public MyRegistry URL, e.g.
     * https://www.myregistry.com/wedding-registry/some-couple-city/5548078
     * or https://www.myregistry.com/Visitors/?registryId=5548078.
     *
     * @return array{url: string, registry_id: int}|null
     */
    public static function parseRegistryUrl(string $url): ?array
    {
        $url   = trim($url);
        $parts = $url !== '' ? wp_parse_url($url) : false;

        if (!is_array($parts) || !in_array(strtolower($parts['scheme'] ?? ''), ['https', 'http'], true)) {
            return null;
        }

        $host = strtolower($parts['host'] ?? '');
        if ($host !== 'myregistry.com' && $host !== 'www.myregistry.com') {
            return null;
        }
        if (isset($parts['user']) || isset($parts['pass']) || isset($parts['port'])) {
            return null;
        }

        parse_str($parts['query'] ?? '', $query);
        $query = array_change_key_case($query, CASE_LOWER);
        $id    = is_string($query['registryid'] ?? null) ? $query['registryid'] : '';

        if ($id === '') {
            $segments = array_values(array_filter(explode('/', (string) ($parts['path'] ?? ''))));
            $id       = (string) end($segments);
        }

        if (!preg_match('/^[1-9][0-9]{0,9}$/', $id) || (int) $id > 2147483647) {
            return null;
        }

        $clean = 'https://www.myregistry.com' . ($parts['path'] ?? '/') . (isset($parts['query']) ? '?' . $parts['query'] : '');

        return ['url' => esc_url_raw($clean, ['https']), 'registry_id' => (int) $id];
    }

    // ── Storage ──────────────────────────────────────────────────────────────

    /** @return array{next_id: int, integrations: array<int, array<string,mixed>>} */
    private function load(): array
    {
        $raw = get_option(self::OPTION_INTEGRATIONS, []);
        $raw = is_array($raw) ? $raw : [];

        $integrations = [];
        foreach ((array) ($raw['integrations'] ?? []) as $id => $item) {
            if (!is_array($item) || (int) $id <= 0 || empty($item['registry_id'])) {
                continue;
            }
            $integrations[(int) $id] = [
                'id'           => (int) $id,
                'name'         => (string) ($item['name'] ?? ''),
                'registry_url' => (string) ($item['registry_url'] ?? ''),
                'registry_id'  => (int) $item['registry_id'],
                'enabled'      => !empty($item['enabled']),
                'interval'     => isset(self::INTERVALS[$item['interval'] ?? '']) ? $item['interval'] : self::INTERVAL_HOURLY,
                'event_ids'    => self::eventIds($item['event_ids'] ?? []),
                'created_at'   => (string) ($item['created_at'] ?? ''),
                'updated_at'   => (string) ($item['updated_at'] ?? ''),
            ];
        }

        $nextId = max((int) ($raw['next_id'] ?? 1), $integrations === [] ? 1 : max(array_keys($integrations)) + 1);

        return ['next_id' => $nextId, 'integrations' => $integrations];
    }

    private function store(array $state): void
    {
        update_option(self::OPTION_INTEGRATIONS, $state, false);
    }

    /** @return int[] */
    private static function eventIds(mixed $value): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', is_array($value) ? $value : []), static fn(int $id): bool => $id > 0)));
        sort($ids);

        return $ids;
    }
}
