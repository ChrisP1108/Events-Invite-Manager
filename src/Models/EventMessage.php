<?php

declare(strict_types=1);

namespace EventsInviteManager\Models;

if (!defined('ABSPATH')) exit;

use EventsInviteManager\Database\DatabaseManager;
use EventsInviteManager\Hooks\EimChangeEvent;

/**
 * Represents a message or admin reply in a conversation thread between an
 * invitation and the admin for a specific (parent) event.
 *
 * Threads are keyed by event + invitation group (`invitation_group_id`, the
 * parent event's invitation group), so individual invitees without a
 * connection group can message too. `connection_group_id` is still recorded
 * when the invitation has one (0 otherwise), and messages written before
 * schema v48 that couldn't be matched to an invitation group
 * (`invitation_group_id` NULL) stay in their connection-group thread — see
 * forThread() and DatabaseManager::maybeBackfillMessageInvitationGroups().
 *
 * Invitee messages are submitted via the frontend REST API; admin replies are
 * created via the admin dashboard. Both live in the same table so they can be
 * rendered as a chronological thread.
 */
final class EventMessage
{
    /**
     * @param int     $id                  Primary key.
     * @param int     $eventId             FK to eim_events.
     * @param int     $connectionGroupId   FK to eim_invitee_connection_groups.
     * @param string  $message             Message body text.
     * @param bool    $isRead              Whether an admin has marked this message as read.
     * @param bool    $isAdminReply        True for admin-sent replies; false for invitee messages.
     * @param string  $createdAt           MySQL DATETIME when the message was submitted (UTC for rows written by this version).
     * @param ?string $connectionGroupName Connection group name (populated by listForAdmin JOIN).
     * @param ?string $eventName           Event name (populated by listForAdmin JOIN).
     * @param ?int    $invitationGroupId   FK to eim_event_invitation_groups (the thread owner), or null for a legacy row.
     * @param ?string $threadName          Connection group name, else the primary invitee's name (listForAdmin JOIN).
     */
    public function __construct(
        public readonly int     $id,
        public readonly int     $eventId,
        public readonly int     $connectionGroupId,
        public readonly string  $message,
        public readonly bool    $isRead,
        public readonly bool    $isAdminReply,
        public readonly string  $createdAt,
        public readonly ?string $connectionGroupName = null,
        public readonly ?string $eventName           = null,
        public readonly ?int    $invitationGroupId   = null,
        public readonly ?string $threadName          = null,
    ) {}

    // ─── Queries ─────────────────────────────────────────────────────────────

    /**
     * Returns invitee messages across all events for the global admin list.
     *
     * Admin replies are excluded — they appear only in the thread panel.
     * JOINs events and connection_groups to include their names for display and sorting.
     *
     * @param string $search Search string (empty = no filter).
     * @param string $sort   Column key: event_name | connection_group_name | message | is_read | created_at.
     * @param string $order  'asc' or 'desc'.
     * @param string $field  Search scope: 'event' | 'connection_group' | 'message' | '' (any).
     * @return self[]
     */
    public static function listForAdmin(string $search, string $sort, string $order, string $field): array
    {
        global $wpdb;

        $msgTable = DatabaseManager::eventMessagesTable();
        $evtTable = DatabaseManager::eventsTable();
        $cgTable  = DatabaseManager::inviteeConnectionGroupsTable();
        $igTable  = DatabaseManager::invitationGroupsTable();
        $invTable = DatabaseManager::inviteesTable();

        $allowedSorts = ['event_name', 'connection_group_name', 'message', 'is_read', 'created_at'];
        $sort  = in_array($sort, $allowedSorts, true) ? $sort : 'created_at';
        $order = $order === 'asc' ? 'ASC' : 'DESC';

        // Who the thread is with: the connection group, or for an individual
        // invitation (no connection group) the primary invitee.
        $threadName = "COALESCE(cg.name, NULLIF(TRIM(CONCAT(COALESCE(inv.first_name, ''), ' ', COALESCE(inv.last_name, ''))), ''))";

        $sortExpr = match ($sort) {
            'event_name'            => "e.name {$order}, m.created_at DESC",
            'connection_group_name' => "thread_name {$order}, m.created_at DESC",
            default                 => "m.{$sort} {$order}, m.id DESC",
        };

        // Show only invitee messages in the global list; admin replies appear in threads.
        $where = 'm.is_admin_reply = 0';
        $args  = [];

        if ($search !== '') {
            $like = '%' . $wpdb->esc_like($search) . '%';
            match ($field) {
                'event'            => [$where .= ' AND e.name LIKE %s',    $args = [$like]],
                'connection_group' => [$where .= " AND {$threadName} LIKE %s", $args = [$like]],
                'message'          => [$where .= ' AND m.message LIKE %s', $args = [$like]],
                default            => [$where .= " AND (e.name LIKE %s OR {$threadName} LIKE %s OR m.message LIKE %s)", $args = [$like, $like, $like]],
            };
        }

        $sql = "SELECT m.*, e.name AS event_name, cg.name AS connection_group_name, {$threadName} AS thread_name
                FROM {$msgTable} m
                LEFT JOIN {$evtTable} e  ON e.id  = m.event_id
                LEFT JOIN {$cgTable}  cg ON cg.id = m.connection_group_id
                LEFT JOIN {$igTable}  ig ON ig.id = m.invitation_group_id
                LEFT JOIN {$invTable} inv ON inv.id = ig.primary_invitee_id
                WHERE {$where}
                ORDER BY {$sortExpr}";

        $rows = empty($args) ? $wpdb->get_results($sql) : $wpdb->get_results($wpdb->prepare($sql, ...$args));

        return array_map(static fn(object $r) => self::fromRow($r), $rows ?? []);
    }

    /**
     * Returns the full conversation thread for an event and connection group,
     * oldest first so it renders naturally top-to-bottom.
     *
     * Includes both invitee messages and admin replies.
     *
     * @return self[]
     */
    public static function forEventGroup(int $eventId, int $groupId): array
    {
        global $wpdb;

        $table = DatabaseManager::eventMessagesTable();
        $rows  = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT * FROM {$table}
                 WHERE event_id = %d AND connection_group_id = %d
                 ORDER BY created_at ASC, id ASC",
                $eventId,
                $groupId
            )
        );

        return array_map(static fn(object $r) => self::fromRow($r), $rows ?? []);
    }

    /**
     * The conversation for one invitation: messages recorded for the parent
     * event's invitation group, plus legacy rows (no invitation group) from
     * the invitation's connection group thread. Oldest first.
     *
     * The invitation group is always resolved server-side from the
     * confirmation code (or by an admin), so one invitation can't read
     * another's thread.
     *
     * @param int $eventId           Parent (root) event ID.
     * @param int $invitationGroupId That event's invitation group ID.
     * @param int $connectionGroupId The invitation's connection group, or 0 when it has none.
     * @return self[]
     */
    public static function forThread(int $eventId, int $invitationGroupId, int $connectionGroupId = 0): array
    {
        global $wpdb;

        $table = DatabaseManager::eventMessagesTable();
        $rows  = $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM {$table}
             WHERE event_id = %d
               AND (invitation_group_id = %d
                    OR (invitation_group_id IS NULL AND %d > 0 AND connection_group_id = %d))
             ORDER BY created_at ASC, id ASC", // phpcs:ignore
            $eventId,
            $invitationGroupId,
            $connectionGroupId,
            $connectionGroupId
        ));

        return array_map(static fn(object $r) => self::fromRow($r), $rows ?? []);
    }

    /**
     * Per-thread invitee-message counts for an event: one row per invitation
     * group, plus one per legacy connection-group thread (rows without an
     * invitation group). Admin replies are excluded from the counts.
     *
     * @param int $eventId
     * @return array<int, array{invitation_group_id: ?int, connection_group_id: int, total: int, unread: int, last_at: string}>
     */
    public static function threadSummaryForEvent(int $eventId): array
    {
        global $wpdb;

        $table = DatabaseManager::eventMessagesTable();
        $rows  = $wpdb->get_results($wpdb->prepare(
            "SELECT invitation_group_id,
                    MAX(connection_group_id)                                              AS connection_group_id,
                    SUM(CASE WHEN is_admin_reply = 0 THEN 1 ELSE 0 END)                  AS total,
                    SUM(CASE WHEN is_admin_reply = 0 AND is_read = 0 THEN 1 ELSE 0 END) AS unread,
                    MAX(created_at)                                                       AS last_at
             FROM {$table}
             WHERE event_id = %d
             GROUP BY invitation_group_id, CASE WHEN invitation_group_id IS NULL THEN connection_group_id ELSE 0 END
             ORDER BY last_at DESC", // phpcs:ignore
            $eventId
        ));

        return array_map(static fn(object $r): array => [
            'invitation_group_id' => $r->invitation_group_id !== null ? (int) $r->invitation_group_id : null,
            'connection_group_id' => (int) $r->connection_group_id,
            'total'               => (int) $r->total,
            'unread'              => (int) $r->unread,
            'last_at'             => (string) $r->last_at,
        ], $rows ?? []);
    }

    /**
     * Returns per-group invitee-message counts for an event.
     *
     * Admin replies are excluded from both the total and unread counts since
     * they are the admin's own messages and need no follow-up read action.
     *
     * @param int $eventId
     * @return array<int, array{total:int, unread:int}> Keyed by connection_group_id.
     */
    public static function summaryForEvent(int $eventId): array
    {
        global $wpdb;

        $table = DatabaseManager::eventMessagesTable();
        $rows  = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT connection_group_id,
                        COUNT(*)                                     AS total,
                        SUM(CASE WHEN is_read = 0 THEN 1 ELSE 0 END) AS unread
                 FROM {$table}
                 WHERE event_id = %d AND is_admin_reply = 0
                 GROUP BY connection_group_id",
                $eventId
            )
        );

        $result = [];
        foreach ($rows ?? [] as $row) {
            $result[(int) $row->connection_group_id] = [
                'total'  => (int) $row->total,
                'unread' => (int) $row->unread,
            ];
        }

        return $result;
    }

    // ─── Single-record lookup ────────────────────────────────────────────────

    public static function find(int $id): ?self
    {
        global $wpdb;
        $table = DatabaseManager::eventMessagesTable();
        $row   = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$table} WHERE id = %d LIMIT 1", $id));
        return $row ? self::fromRow($row) : null;
    }

    // ─── Mutations ───────────────────────────────────────────────────────────

    /**
     * Inserts a new invitee message and returns its ID, or false on failure.
     */
    public static function create(int $eventId, int $groupId, string $message, ?int $invitationGroupId = null): int|false
    {
        global $wpdb;

        $result = $wpdb->insert(
            DatabaseManager::eventMessagesTable(),
            self::insertRow($eventId, $groupId, $message, false, $invitationGroupId),
            self::insertFormats($invitationGroupId)
        );

        $id = $result ? (int) $wpdb->insert_id : false;
        if ($id !== false) {
            EimChangeEvent::dispatch(EimChangeEvent::TYPE_MESSAGE, EimChangeEvent::ADDED, self::find($id));
        }
        return $id;
    }

    /**
     * Inserts an admin reply into the thread and returns its ID, or false on failure.
     *
     * Admin replies are always inserted with is_read=1 since the admin wrote them.
     */
    public static function createAdminReply(int $eventId, int $groupId, string $message, ?int $invitationGroupId = null): int|false
    {
        global $wpdb;

        $result = $wpdb->insert(
            DatabaseManager::eventMessagesTable(),
            self::insertRow($eventId, $groupId, $message, true, $invitationGroupId),
            self::insertFormats($invitationGroupId)
        );

        $id = $result ? (int) $wpdb->insert_id : false;
        if ($id !== false) {
            EimChangeEvent::dispatch(EimChangeEvent::TYPE_MESSAGE, EimChangeEvent::ADDED, self::find($id));
        }
        return $id;
    }

    /**
     * Marks all invitee messages in an event+group thread as read.
     *
     * Called automatically when an admin posts a reply, signalling they have
     * read all outstanding messages before responding.
     */
    public static function markThreadRead(int $eventId, int $groupId, ?int $invitationGroupId = null): void
    {
        global $wpdb;

        if ($invitationGroupId !== null && $invitationGroupId > 0) {
            $table = DatabaseManager::eventMessagesTable();
            $wpdb->query($wpdb->prepare(
                "UPDATE {$table} SET is_read = 1
                 WHERE event_id = %d AND is_admin_reply = 0
                   AND (invitation_group_id = %d OR (invitation_group_id IS NULL AND %d > 0 AND connection_group_id = %d))", // phpcs:ignore
                $eventId,
                $invitationGroupId,
                $groupId,
                $groupId
            ));
            return;
        }

        $wpdb->update(
            DatabaseManager::eventMessagesTable(),
            ['is_read' => 1],
            ['event_id' => $eventId, 'connection_group_id' => $groupId, 'is_admin_reply' => 0],
            ['%d'],
            ['%d', '%d', '%d']
        );
    }

    /**
     * Sets the is_read flag on a message.
     */
    public static function setRead(int $id, bool $isRead): bool
    {
        global $wpdb;

        $result = $wpdb->update(
            DatabaseManager::eventMessagesTable(),
            ['is_read' => $isRead ? 1 : 0],
            ['id'      => $id],
            ['%d'],
            ['%d']
        );

        return $result !== false;
    }

    /**
     * Deletes a single message by ID.
     */
    public static function delete(int $id): bool
    {
        global $wpdb;

        $snapshot = self::find($id);
        $ok       = (bool) $wpdb->delete(
            DatabaseManager::eventMessagesTable(),
            ['id' => $id],
            ['%d']
        );
        if ($ok && $snapshot !== null) {
            EimChangeEvent::dispatch(EimChangeEvent::TYPE_MESSAGE, EimChangeEvent::DELETED, $snapshot);
        }
        return $ok;
    }

    /**
     * Deletes all messages for a given event (used when deleting an event).
     */
    public static function deleteForEvent(int $eventId): void
    {
        global $wpdb;

        $wpdb->delete(
            DatabaseManager::eventMessagesTable(),
            ['event_id' => $eventId],
            ['%d']
        );
    }

    // ─── Private ─────────────────────────────────────────────────────────────

    private static function fromRow(object $row): self
    {
        return new self(
            id:                  (int)    $row->id,
            eventId:             (int)    $row->event_id,
            connectionGroupId:   (int)    $row->connection_group_id,
            message:             (string) ($row->message       ?? ''),
            isRead:              (bool)   ($row->is_read       ?? false),
            isAdminReply:        (bool)   ($row->is_admin_reply ?? false),
            createdAt:           (string) ($row->created_at    ?? ''),
            connectionGroupName: isset($row->connection_group_name) ? (string) $row->connection_group_name : null,
            eventName:           isset($row->event_name)            ? (string) $row->event_name            : null,
            invitationGroupId:   isset($row->invitation_group_id) && $row->invitation_group_id !== null ? (int) $row->invitation_group_id : null,
            threadName:          isset($row->thread_name)           ? (string) $row->thread_name           : null,
        );
    }

    /** @return array<string, int|string> */
    private static function insertRow(int $eventId, int $groupId, string $message, bool $isAdmin, ?int $invitationGroupId): array
    {
        $row = [
            'event_id'            => $eventId,
            'connection_group_id' => max(0, $groupId),
            'message'             => $message,
            'is_read'             => $isAdmin ? 1 : 0,
            'is_admin_reply'      => $isAdmin ? 1 : 0,
            // Explicit UTC: the column default (CURRENT_TIMESTAMP) follows the
            // database server's time zone, but the admin and guest views read
            // created_at as UTC.
            'created_at'          => current_time('mysql', true),
        ];

        if ($invitationGroupId !== null && $invitationGroupId > 0) {
            $row['invitation_group_id'] = $invitationGroupId;
        }

        return $row;
    }

    /** @return string[] */
    private static function insertFormats(?int $invitationGroupId): array
    {
        $formats = ['%d', '%d', '%s', '%d', '%d', '%s'];

        if ($invitationGroupId !== null && $invitationGroupId > 0) {
            $formats[] = '%d';
        }

        return $formats;
    }
}
