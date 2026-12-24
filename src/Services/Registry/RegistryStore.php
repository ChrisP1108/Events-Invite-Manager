<?php

declare(strict_types=1);

namespace EventsInviteManager\Services\Registry;

if (!defined('ABSPATH')) exit;

/**
 * Per-integration snapshot and sync diagnostics, and per-registry local
 * display metadata, each in its own non-autoloaded option:
 *
 *   eim_registry_snapshot_{integrationId}  last successful normalized snapshot
 *   eim_registry_status_{integrationId}    sync diagnostics (attempts, errors, retry)
 *   eim_registry_meta_{registryId}         admin-authored descriptions and categories
 *
 * A snapshot records its registry ID; one whose registry doesn't match the
 * integration's current registry is ignored, so changing an integration's
 * URL can never show another registry's products.
 *
 * Metadata is keyed by the stable external identity (registry ID + MyRegistry
 * gift ID), separately from local Gift records, and survives syncs. Entries
 * for gifts that disappear from the registry are kept (so they come back if
 * the gift returns) and purged after METADATA_RETENTION days of absence.
 */
class RegistryStore
{
    public const SNAPSHOT_PREFIX = 'eim_registry_snapshot_';
    public const STATUS_PREFIX   = 'eim_registry_status_';
    public const META_PREFIX     = 'eim_registry_meta_';

    /** Every option this feature owns starts with this. */
    public const OWNED_PREFIX = 'eim_registry_';

    public const METADATA_RETENTION_DAYS = 180;

    public const DESCRIPTION_MAX = 1000;

    // ── Snapshots ────────────────────────────────────────────────────────────

    /**
     * The last successful snapshot for an integration, if it matches the
     * integration's registry.
     *
     * @return array<string,mixed>|null
     */
    public function snapshot(array $integration): ?array
    {
        $snapshot = get_option(self::SNAPSHOT_PREFIX . $integration['id'], null);

        if (!is_array($snapshot)
            || (int) ($snapshot['schema_version'] ?? 0) !== RegistryNormalizer::SCHEMA_VERSION
            || (int) ($snapshot['registry_id'] ?? 0) !== $integration['registry_id']
            || !is_array($snapshot['gifts'] ?? null)) {
            return null;
        }

        return $snapshot;
    }

    public function snapshotOptionName(int $integrationId): string
    {
        return self::SNAPSHOT_PREFIX . $integrationId;
    }

    // ── Status ───────────────────────────────────────────────────────────────

    /** @return array<string,mixed> */
    public function status(int $integrationId): array
    {
        $stored = get_option(self::STATUS_PREFIX . $integrationId, []);

        return array_merge(self::defaultStatus(), is_array($stored) ? $stored : []);
    }

    /** @param array<string,mixed> $changes */
    public function updateStatus(int $integrationId, array $changes): array
    {
        // Read straight from the database: another process may have written it.
        RegistrySyncLock::flushCache(self::STATUS_PREFIX . $integrationId);
        $status = array_merge($this->status($integrationId), $changes);
        update_option(self::STATUS_PREFIX . $integrationId, $status, false);

        return $status;
    }

    /** @return array<string,mixed> */
    public static function defaultStatus(): array
    {
        return [
            'state'                => 'never',   // never | queued | running | success | error
            'last_attempt_at'      => 0,
            'last_finished_at'     => 0,
            'last_success_at'      => 0,
            'last_trigger'         => '',
            'last_duration_ms'     => 0,
            'last_error'           => null,      // {code, message, at, http_status}
            'consecutive_failures' => 0,
            'next_retry_at'        => 0,
            'not_before'           => 0,         // honours Retry-After
            'queued_at'            => 0,
            'warnings'             => [],
            'last_changes'         => null,      // {added, removed, changed}
        ];
    }

    // ── Metadata ─────────────────────────────────────────────────────────────

    /** @return array<int, array{description: string, category_ids: int[]}> Keyed by MyRegistry gift ID. */
    public function metadata(int $registryId): array
    {
        $stored = get_option(self::META_PREFIX . $registryId, []);
        $out    = [];

        foreach ((array) ($stored['gifts'] ?? []) as $giftId => $entry) {
            if ((int) $giftId <= 0 || !is_array($entry)) {
                continue;
            }
            $out[(int) $giftId] = [
                'description'  => (string) ($entry['description'] ?? ''),
                'category_ids' => array_values(array_filter(array_map('intval', (array) ($entry['category_ids'] ?? [])))),
                'absent_since' => (int) ($entry['absent_since'] ?? 0),
            ];
        }

        return $out;
    }

    /**
     * Saves one gift's description and/or categories; null leaves a field unchanged.
     *
     * @param int[]|null $categoryIds
     */
    public function saveMetadata(int $registryId, int $giftId, ?string $description, ?array $categoryIds): void
    {
        $this->saveMetadataMany($registryId, [$giftId => ['description' => $description, 'category_ids' => $categoryIds]]);
    }

    /**
     * @param array<int, array{description?: ?string, category_ids?: ?int[]}> $changes Keyed by gift ID.
     */
    public function saveMetadataMany(int $registryId, array $changes): void
    {
        $name = self::META_PREFIX . $registryId;
        RegistrySyncLock::flushCache($name);
        $all  = $this->metadata($registryId);

        foreach ($changes as $giftId => $change) {
            $entry = $all[$giftId] ?? ['description' => '', 'category_ids' => [], 'absent_since' => 0];

            if (array_key_exists('description', $change) && $change['description'] !== null) {
                $entry['description'] = mb_substr(trim(sanitize_textarea_field($change['description'])), 0, self::DESCRIPTION_MAX);
            }
            if (array_key_exists('category_ids', $change) && $change['category_ids'] !== null) {
                $ids = array_values(array_unique(array_filter(array_map('intval', $change['category_ids']))));
                sort($ids);
                $entry['category_ids'] = $ids;
            }

            $all[$giftId] = $entry;
        }

        $this->storeMetadata($registryId, $all);
    }

    /**
     * Records which gifts are present after a successful sync: returning gifts
     * lose their absence date, newly missing ones get one, and entries absent
     * longer than the retention period are purged.
     *
     * @param int[] $presentGiftIds
     */
    public function reconcileMetadata(int $registryId, array $presentGiftIds, int $now): void
    {
        $name = self::META_PREFIX . $registryId;
        RegistrySyncLock::flushCache($name);
        $all     = $this->metadata($registryId);
        $present = array_flip($presentGiftIds);
        $cutoff  = $now - self::METADATA_RETENTION_DAYS * DAY_IN_SECONDS;
        $changed = false;

        foreach ($all as $giftId => $entry) {
            if (isset($present[$giftId])) {
                if ($entry['absent_since'] !== 0) {
                    $all[$giftId]['absent_since'] = 0;
                    $changed = true;
                }
            } elseif ($entry['absent_since'] === 0) {
                $all[$giftId]['absent_since'] = $now;
                $changed = true;
            } elseif ($entry['absent_since'] < $cutoff) {
                unset($all[$giftId]);
                $changed = true;
            }
        }

        if ($changed) {
            $this->storeMetadata($registryId, $all);
        }
    }

    // ── Removal ──────────────────────────────────────────────────────────────

    /** Deletes an integration's snapshot and status (and, optionally, its registry's metadata). */
    public function forgetIntegration(int $integrationId, ?int $registryId = null): void
    {
        delete_option(self::SNAPSHOT_PREFIX . $integrationId);
        delete_option(self::STATUS_PREFIX . $integrationId);

        if ($registryId !== null) {
            delete_option(self::META_PREFIX . $registryId);
        }
    }

    /**
     * Deletes every option the registry feature owns (uninstall). Other EIM
     * options and tables are untouched.
     */
    public static function deleteAllOwnedData(): int
    {
        global $wpdb;

        $like  = $wpdb->esc_like(self::OWNED_PREFIX) . '%';
        $names = $wpdb->get_col($wpdb->prepare("SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $like));

        foreach ($names as $name) {
            delete_option($name);
            RegistrySyncLock::flushCache($name);
        }

        return count($names);
    }

    private function storeMetadata(int $registryId, array $all): void
    {
        $gifts = [];
        foreach ($all as $giftId => $entry) {
            // Nothing worth keeping: drop the row.
            if ($entry['description'] === '' && $entry['category_ids'] === []) {
                continue;
            }
            $gifts[$giftId] = $entry;
        }

        if ($gifts === []) {
            delete_option(self::META_PREFIX . $registryId);
            return;
        }

        update_option(self::META_PREFIX . $registryId, ['gifts' => $gifts], false);
    }
}
