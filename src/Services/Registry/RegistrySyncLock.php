<?php

declare(strict_types=1);

namespace EventsInviteManager\Services\Registry;

if (!defined('ABSPATH')) exit;

/**
 * Database-backed lease for one integration's sync, plus the guarded write
 * that publishes a snapshot. All of the feature's concurrency-specific SQL
 * lives here.
 *
 * The lease is a row in the options table (`eim_registry_lock_{id}`) whose
 * value is JSON: { owner, expires, gen }.
 *
 *   - Acquire: `INSERT IGNORE` creates the row atomically (the options table's
 *     UNIQUE option_name makes this exclusive). If the row exists and is
 *     released or expired, a compare-and-swap UPDATE (`WHERE option_value =
 *     <the exact value read>`) takes it over; only one contender's UPDATE can
 *     match. WordPress's add_option() is an upsert in this checkout, so it is
 *     deliberately not used.
 *   - Every acquisition increments `gen`, a fencing token.
 *   - Release is owner-checked by the same compare-and-swap; the row stays
 *     (marked released) so the fencing token keeps increasing.
 *   - guardedWrite() publishes a value inside a short transaction that locks
 *     the lease row (SELECT … FOR UPDATE), confirms this worker still owns it,
 *     and refuses to overwrite a value written under a newer generation. A
 *     takeover's UPDATE waits on that row lock, so a worker whose lease was
 *     taken over can no longer write. No transaction is open during network
 *     requests.
 *
 * Option values are written with direct SQL, so the object cache entries for
 * those options are deleted afterwards.
 */
class RegistrySyncLock
{
    public const PREFIX = 'eim_registry_lock_';

    /** @var callable(): int */
    private $clock;

    public function __construct(?callable $clock = null)
    {
        $this->clock = $clock ?? static fn(): int => time();
    }

    /**
     * @return array{name: string, value: string, owner: string, gen: int, expires: int}|null The lease, or null when another worker holds it.
     */
    public function acquire(string $key, int $ttl): ?array
    {
        global $wpdb;

        $name  = self::PREFIX . $key;
        $owner = wp_generate_uuid4();
        $now   = ($this->clock)();
        $value = self::encode($owner, $now + $ttl, 1);

        $inserted = $wpdb->query($wpdb->prepare(
            "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'off')",
            $name,
            $value
        ));

        if ($inserted === 1) {
            self::flushCache($name);
            return ['name' => $name, 'value' => $value, 'owner' => $owner, 'gen' => 1, 'expires' => $now + $ttl];
        }

        $current = $this->read($name);
        if ($current === null) {
            return null;
        }

        $state = self::decode($current);
        if ($state['owner'] !== '' && $state['expires'] > $now) {
            return null; // held and not expired
        }

        $gen   = $state['gen'] + 1;
        $value = self::encode($owner, $now + $ttl, $gen);

        $swapped = $wpdb->query($wpdb->prepare(
            "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s",
            $value,
            $name,
            $current
        ));
        self::flushCache($name);

        return $swapped === 1
            ? ['name' => $name, 'value' => $value, 'owner' => $owner, 'gen' => $gen, 'expires' => $now + $ttl]
            : null;
    }

    /** Releases a lease this worker still owns. Returns false if it was taken over. */
    public function release(array $lease): bool
    {
        global $wpdb;

        $state    = self::decode($lease['value']);
        $released = self::encode('', 0, $state['gen']);

        $done = $wpdb->query($wpdb->prepare(
            "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s",
            $released,
            $lease['name'],
            $lease['value']
        ));
        self::flushCache($lease['name']);

        return $done === 1;
    }

    /** Whether the lease row still holds exactly this worker's lease. */
    public function owns(array $lease): bool
    {
        return $this->read($lease['name']) === $lease['value'];
    }

    /** Whether someone currently holds an unexpired lease for the key. */
    public function isHeld(string $key): bool
    {
        $current = $this->read(self::PREFIX . $key);
        if ($current === null) {
            return false;
        }
        $state = self::decode($current);

        return $state['owner'] !== '' && $state['expires'] > ($this->clock)();
    }

    /**
     * Writes an option only while this worker owns the lease and no value from
     * a newer generation is stored. The value is stored with `generation` set
     * to the lease's fencing token.
     *
     * @param array<string,mixed> $value
     */
    public function guardedWrite(array $lease, string $optionName, array $value): bool
    {
        global $wpdb;

        $value['generation'] = $lease['gen'];
        $serialized          = maybe_serialize($value);
        $ok                  = false;

        $wpdb->query('START TRANSACTION');

        try {
            $held = $wpdb->get_var($wpdb->prepare(
                "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s FOR UPDATE",
                $lease['name']
            ));

            if ($held === $lease['value']) {
                $existing = $wpdb->get_var($wpdb->prepare(
                    "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s FOR UPDATE",
                    $optionName
                ));
                $existing = is_string($existing) ? maybe_unserialize($existing) : null;
                $stored   = is_array($existing) ? (int) ($existing['generation'] ?? 0) : 0;

                if ($stored <= $lease['gen']) {
                    $written = $wpdb->query($wpdb->prepare(
                        "INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'off')
                         ON DUPLICATE KEY UPDATE option_value = VALUES(option_value)",
                        $optionName,
                        $serialized
                    ));
                    $ok = $written !== false;
                }
            }
        } finally {
            $wpdb->query($ok ? 'COMMIT' : 'ROLLBACK');
            self::flushCache($optionName);
        }

        return $ok;
    }

    /** Removes a key's lease row (integration removal and uninstall). */
    public function forget(string $key): void
    {
        delete_option(self::PREFIX . $key);
    }

    /** Clears every object-cache copy of an option written with direct SQL. */
    public static function flushCache(string $name): void
    {
        wp_cache_delete($name, 'options');

        $notOptions = wp_cache_get('notoptions', 'options');
        if (is_array($notOptions) && isset($notOptions[$name])) {
            unset($notOptions[$name]);
            wp_cache_set('notoptions', $notOptions, 'options');
        }
    }

    private function read(string $name): ?string
    {
        global $wpdb;

        $value = $wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $name));

        return is_string($value) ? $value : null;
    }

    private static function encode(string $owner, int $expires, int $gen): string
    {
        return (string) wp_json_encode(['owner' => $owner, 'expires' => $expires, 'gen' => $gen]);
    }

    /** @return array{owner: string, expires: int, gen: int} */
    private static function decode(string $value): array
    {
        $data = json_decode($value, true);
        $data = is_array($data) ? $data : [];

        return [
            'owner'   => is_string($data['owner'] ?? null) ? $data['owner'] : '',
            'expires' => (int) ($data['expires'] ?? 0),
            'gen'     => max(0, (int) ($data['gen'] ?? 0)),
        ];
    }
}
