<?php

declare(strict_types=1);

namespace EventsInviteManager\Models;

if (!defined('ABSPATH')) exit;

use EventsInviteManager\Database\DatabaseManager;

/**
 * Files attached to plugin records (eim_attachment_map).
 *
 * Each row links an entity — a global budget item or an event note — to a
 * WordPress Media Library attachment of any type: a PDF invoice, quote or
 * estimate, a contract, a receipt, extra photos. Budget files belong to the
 * global BudgetItem (like its notes and image), so every plan that uses the
 * item shows the same files.
 *
 * Only the link is stored here: removing a file from a record, or deleting the
 * record, never deletes the Media Library file. When a file is deleted from
 * the Media Library its links are removed (deleteForAttachment(), hooked to
 * `delete_attachment`), and readers skip any link whose attachment is gone.
 */
final class FileAttachment
{
    /** A global budget item (eim_budget_items). */
    public const ENTITY_BUDGET_ITEM = 'budget_item';

    /** An event note (eim_event_notes). */
    public const ENTITY_EVENT_NOTE = 'event_note';

    /**
     * Returns the attachment IDs linked to one record, in display order.
     *
     * @return int[]
     */
    public static function idsFor(string $entityType, int $entityId): array
    {
        return self::idsForMany($entityType, [$entityId])[$entityId] ?? [];
    }

    /**
     * Returns a map of entityId → attachment IDs (display order) for a batch of
     * records of one type, skipping attachments that no longer exist. One
     * query, so list tables can call it once per page.
     *
     * @param int[] $entityIds
     * @return array<int,int[]>
     */
    public static function idsForMany(string $entityType, array $entityIds): array
    {
        global $wpdb;

        $entityIds = array_values(array_unique(array_filter(array_map('intval', $entityIds), static fn(int $id): bool => $id > 0)));

        if (empty($entityIds)) {
            return [];
        }

        DatabaseManager::maybeCreateAttachmentMapTable();

        $table        = DatabaseManager::attachmentMapTable();
        $placeholders = implode(',', array_fill(0, count($entityIds), '%d'));
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT a.entity_id, a.attachment_id
                 FROM {$table} a
                 INNER JOIN {$wpdb->posts} p ON p.ID = a.attachment_id AND p.post_type = 'attachment'
                 WHERE a.entity_type = %s AND a.entity_id IN ({$placeholders})
                 ORDER BY a.entity_id ASC, a.sort_order ASC, a.id ASC",
                $entityType,
                ...$entityIds
            )
        );

        $map = [];
        foreach ($rows ?? [] as $row) {
            $map[(int) $row->entity_id][] = (int) $row->attachment_id;
        }
        return $map;
    }

    /**
     * Replaces a record's files with the given attachments, in the given
     * order. IDs that are not Media Library attachments are dropped, and
     * duplicates keep their first position.
     *
     * @param array<int|string> $attachmentIds
     */
    public static function sync(string $entityType, int $entityId, array $attachmentIds): void
    {
        global $wpdb;

        if ($entityId <= 0) {
            return;
        }

        DatabaseManager::maybeCreateAttachmentMapTable();

        $table = DatabaseManager::attachmentMapTable();
        $ids   = self::sanitizeIds($attachmentIds);

        if (empty($ids)) {
            self::deleteForEntity($entityType, $entityId);
            return;
        }

        // Drop links that are no longer wanted, then upsert the rest in order.
        $placeholders = implode(',', array_fill(0, count($ids), '%d'));
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $wpdb->query($wpdb->prepare(
            "DELETE FROM {$table} WHERE entity_type = %s AND entity_id = %d AND attachment_id NOT IN ({$placeholders})",
            $entityType,
            $entityId,
            ...$ids
        ));

        foreach ($ids as $position => $attachmentId) {
            // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
            $wpdb->query($wpdb->prepare(
                "INSERT INTO {$table} (entity_type, entity_id, attachment_id, sort_order)
                 VALUES (%s, %d, %d, %d)
                 ON DUPLICATE KEY UPDATE sort_order = VALUES(sort_order)",
                $entityType,
                $entityId,
                $attachmentId,
                $position
            ));
        }
    }

    /** Removes every file link for a record (the Media Library files are kept). */
    public static function deleteForEntity(string $entityType, int $entityId): void
    {
        global $wpdb;

        if ($entityId <= 0) {
            return;
        }

        DatabaseManager::maybeCreateAttachmentMapTable();
        $wpdb->delete(
            DatabaseManager::attachmentMapTable(),
            ['entity_type' => $entityType, 'entity_id' => $entityId],
            ['%s', '%d']
        );
    }

    /**
     * Removes the links to an attachment that is being deleted from the Media
     * Library. Hooked to `delete_attachment`.
     */
    public static function deleteForAttachment(int $attachmentId): void
    {
        global $wpdb;

        if ($attachmentId <= 0) {
            return;
        }

        $table = DatabaseManager::attachmentMapTable();
        if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $table)) !== $table) {
            return;
        }

        $wpdb->delete($table, ['attachment_id' => $attachmentId], ['%d']);
    }

    /**
     * Keeps only IDs of existing Media Library attachments, de-duplicated in
     * first-seen order.
     *
     * @param array<int|string> $attachmentIds
     * @return int[]
     */
    public static function sanitizeIds(array $attachmentIds): array
    {
        $ids = [];
        foreach ($attachmentIds as $raw) {
            $id = (int) $raw;
            if ($id <= 0 || in_array($id, $ids, true)) {
                continue;
            }
            $post = get_post($id);
            if ($post && $post->post_type === 'attachment') {
                $ids[] = $id;
            }
        }
        return $ids;
    }

    /**
     * Describes attachments for rendering, exports and the admin file picker.
     *
     * kind is 'image', 'pdf' or 'file'; thumb_url is set for images only.
     *
     * @param int[] $attachmentIds
     * @return array<int,array{id:int,title:string,filename:string,url:string,mime:string,kind:string,thumb_url:string,size:string}>
     */
    public static function describe(array $attachmentIds): array
    {
        $files = [];

        foreach ($attachmentIds as $attachmentId) {
            $attachmentId = (int) $attachmentId;
            $url          = $attachmentId > 0 ? wp_get_attachment_url($attachmentId) : false;
            if (!is_string($url) || $url === '') {
                continue;
            }

            $mime     = (string) get_post_mime_type($attachmentId);
            $path     = get_attached_file($attachmentId);
            $filename = is_string($path) && $path !== '' ? wp_basename($path) : wp_basename((string) parse_url($url, PHP_URL_PATH));
            $isImage  = wp_attachment_is_image($attachmentId);
            $thumb    = $isImage ? wp_get_attachment_image_url($attachmentId, 'thumbnail') : false;
            $bytes    = is_string($path) && $path !== '' && is_file($path) ? (int) filesize($path) : 0;

            $files[] = [
                'id'        => $attachmentId,
                'title'     => get_the_title($attachmentId) ?: $filename,
                'filename'  => $filename,
                'url'       => $url,
                'mime'      => $mime,
                'kind'      => $isImage ? 'image' : ($mime === 'application/pdf' ? 'pdf' : 'file'),
                'thumb_url' => is_string($thumb) ? $thumb : '',
                'size'      => $bytes > 0 ? (string) size_format($bytes, $bytes >= MB_IN_BYTES ? 1 : 0) : '',
            ];
        }

        return $files;
    }

    /**
     * describe() for every record in a batch.
     *
     * @param int[] $entityIds
     * @return array<int,array<int,array<string,mixed>>> entityId → describe() rows
     */
    public static function describeForMany(string $entityType, array $entityIds): array
    {
        $map = [];
        foreach (self::idsForMany($entityType, $entityIds) as $entityId => $attachmentIds) {
            $map[$entityId] = self::describe($attachmentIds);
        }
        return $map;
    }

    /**
     * Compact export shape for CSV/JSON exports.
     *
     * @param array<int,array<string,mixed>> $files describe() rows.
     * @return array<int,array{attachment_id:int,title:string,filename:string,mime_type:string,url:string}>
     */
    public static function exportRows(array $files): array
    {
        return array_map(static fn(array $f): array => [
            'attachment_id' => (int) $f['id'],
            'title'         => (string) $f['title'],
            'filename'      => (string) $f['filename'],
            'mime_type'     => (string) $f['mime'],
            'url'           => (string) $f['url'],
        ], array_values($files));
    }
}
