<?php

declare(strict_types=1);

namespace EventsInviteManager\Models;

if (!defined('ABSPATH')) exit;

use EventsInviteManager\Database\DatabaseManager;
use EventsInviteManager\Hooks\EimChangeEvent;
use EventsInviteManager\Services\ChildEventInvitationSync;
use EventsInviteManager\Services\GuestRequestAnswers;
use EventsInviteManager\Services\GuestRequestPhoto;
use EventsInviteManager\Services\RsvpBundle;
use EventsInviteManager\Services\RsvpBundleResolver;
use EventsInviteManager\Services\RsvpBundleWriter;

/**
 * A guest's request to add another person to their invitation.
 *
 * Requests are sent from the guest dashboard (POST /request-guest) with the
 * person's contact details, optionally a photo (GuestRequestPhoto) and their
 * RSVP answers (see GuestRequestAnswers) and wait for an admin. On
 * approval the person becomes an invitee, joins the invitation (and its
 * connection group, when it has one) and their answers are saved as their
 * RSVP, all in one transaction. Guests can cancel a request while it waits.
 */
final class RequestedInviteeAddOn
{
    public const STATUS_PENDING   = 'pending';
    public const STATUS_APPROVED  = 'approved';
    public const STATUS_DENIED    = 'denied';
    public const STATUS_CANCELLED = 'cancelled';

    public function __construct(
        public readonly int     $id,
        public readonly int     $connectionGroupId,
        public readonly string  $connectionGroupName,
        public readonly ?int    $eventId,
        public readonly ?string $eventName,
        public readonly ?int    $invitationGroupId,
        public readonly string  $firstName,
        public readonly string  $lastName,
        public readonly string  $email,
        public readonly string  $phone,
        public readonly string  $streetAddress,
        public readonly string  $city,
        public readonly string  $state,
        public readonly string  $zipCode,
        public readonly int     $imageAttachmentId,
        public readonly string  $notes,
        public readonly string  $status,
        public readonly ?int    $approvedInviteeId,
        public readonly ?string $reviewedAt,
        public readonly string  $createdAt,
        /** @var array<string,mixed> The person's RSVP answers (GuestRequestAnswers); empty when the request has none. */
        public readonly array   $answers = [],
        /** Who asked: the connection group's name, or the primary invitee's for a one-person invitation. */
        public readonly string  $requestedBy = '',
        public readonly ?int    $primaryInviteeId = null,
    ) {}

    public function isPending(): bool
    {
        return $this->status === self::STATUS_PENDING;
    }

    public function statusLabel(): string
    {
        return match ($this->status) {
            self::STATUS_APPROVED  => 'Approved',
            self::STATUS_DENIED    => 'Denied',
            self::STATUS_CANCELLED => 'Cancelled',
            default                => 'Pending',
        };
    }

    public function fullName(): string
    {
        return trim($this->firstName . ' ' . $this->lastName);
    }

    /** The postal address on one line, or '' when none was given. */
    public function addressLine(): string
    {
        return implode(', ', array_filter(
            [$this->streetAddress, $this->city, trim($this->state . ' ' . $this->zipCode)],
            static fn(string $part): bool => $part !== ''
        ));
    }

    // -------------------------------------------------------------------------
    // Static finders
    // -------------------------------------------------------------------------

    public static function find(int $id): ?self
    {
        global $wpdb;

        $row = $wpdb->get_row($wpdb->prepare(self::selectSql() . ' WHERE r.id = %d LIMIT 1', $id));

        return $row ? self::fromRow($row) : null;
    }

    /**
     * Returns all requests for admin list display, optionally filtered/sorted.
     *
     * @param string $search      Text search query.
     * @param string $sort        Sort column key.
     * @param string $order       'asc' or 'desc'.
     * @param string $field       Specific column to restrict search to, or '' for any.
     * @return self[]
     */
    public static function listForAdmin(string $search, string $sort, string $order, string $field): array
    {
        return self::listWhere('1 = 1', $search, $sort, $order, $field);
    }

    /**
     * Returns requests for a specific event, optionally filtered/sorted.
     *
     * Used by the per-event section on the event edit screen.
     *
     * @param int    $eventId
     * @param string $search
     * @param string $sort
     * @param string $order
     * @param string $field
     * @return self[]
     */
    public static function listForEvent(int $eventId, string $search, string $sort, string $order, string $field): array
    {
        return self::listWhere('r.event_id = ' . $eventId, $search, $sort, $order, $field);
    }

    /** How many requests are waiting for an admin. */
    public static function pendingCount(): int
    {
        global $wpdb;

        self::maybeCreateTable();
        $table = DatabaseManager::requestedInviteeAddOnsTable();

        return (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$table} WHERE status = %s", self::STATUS_PENDING));
    }

    /**
     * One invitation's requests for its guests to see, oldest first: without
     * cancelled ones, and without approved ones whose person has since been
     * taken off the invitation.
     *
     * @param int $invitationGroupId
     * @return self[]
     */
    public static function listForInvitation(int $invitationGroupId): array
    {
        global $wpdb;

        $members = DatabaseManager::invitationGroupMembersTable();

        $rows = $wpdb->get_results($wpdb->prepare(
            self::selectSql() . "
             LEFT JOIN {$members} m ON m.group_id = r.invitation_group_id AND m.invitee_id = r.approved_invitee_id
             WHERE r.invitation_group_id = %d
               AND r.status <> %s
               AND (r.status <> %s OR m.id IS NOT NULL)
             ORDER BY r.id ASC",
            $invitationGroupId,
            self::STATUS_CANCELLED,
            self::STATUS_APPROVED
        ));

        return array_map(static fn(object $r) => self::fromRow($r), $rows ?? []);
    }

    // -------------------------------------------------------------------------
    // CRUD
    // -------------------------------------------------------------------------

    /**
     * Creates a new add-on request (called from the REST API on frontend submission).
     *
     * @param array<string,mixed> $data
     * @return int|false New request ID, or false on failure.
     */
    public static function create(array $data): int|false
    {
        global $wpdb;

        $result = $wpdb->insert(DatabaseManager::requestedInviteeAddOnsTable(), [
            'connection_group_id' => (int) ($data['connection_group_id'] ?? 0),
            'event_id'            => isset($data['event_id']) ? (int) $data['event_id'] : null,
            'invitation_group_id' => isset($data['invitation_group_id']) ? (int) $data['invitation_group_id'] : null,
            'first_name'          => (string) ($data['first_name'] ?? ''),
            'last_name'           => (string) ($data['last_name'] ?? ''),
            'email'               => strtolower(trim((string) ($data['email'] ?? ''))),
            'phone'               => (string) ($data['phone'] ?? ''),
            'street_address'      => (string) ($data['street_address'] ?? ''),
            'city'                => (string) ($data['city'] ?? ''),
            'state'               => (string) ($data['state'] ?? ''),
            'zip_code'            => (string) ($data['zip_code'] ?? ''),
            'image_attachment_id' => (int) ($data['image_attachment_id'] ?? 0),
            'notes'               => (string) ($data['notes'] ?? ''),
            'answers'             => !empty($data['answers']) ? wp_json_encode($data['answers']) : null,
            'status'              => self::STATUS_PENDING,
        ]);

        $id = $result ? (int) $wpdb->insert_id : false;
        if ($id !== false) {
            EimChangeEvent::dispatch(EimChangeEvent::TYPE_REQUESTED_ADD_ON, EimChangeEvent::ADDED, self::find($id));
        }
        return $id;
    }

    /**
     * Updates mutable fields on an existing request (admin edits typos before approving).
     *
     * @param int                  $id
     * @param array<string, mixed> $data
     * @return bool
     */
    public static function update(int $id, array $data): bool
    {
        global $wpdb;

        $fields = [];
        foreach (['first_name', 'last_name', 'phone', 'street_address', 'city', 'state', 'zip_code', 'notes'] as $key) {
            if (array_key_exists($key, $data)) {
                $fields[$key] = (string) $data[$key];
            }
        }
        if (array_key_exists('email', $data)) {
            $fields['email'] = strtolower(trim((string) $data['email']));
        }
        if (array_key_exists('image_attachment_id', $data)) {
            $fields['image_attachment_id'] = (int) $data['image_attachment_id'];
        }

        if (empty($fields)) {
            return true;
        }

        $result = $wpdb->update(DatabaseManager::requestedInviteeAddOnsTable(), $fields, ['id' => $id]);
        $ok = $result !== false;
        if ($ok) {
            EimChangeEvent::dispatch(EimChangeEvent::TYPE_REQUESTED_ADD_ON, EimChangeEvent::EDITED, self::find($id));
        }
        return $ok;
    }

    /**
     * Approves a request: the person becomes an invitee, joins the invitation
     * on the parent event and all its child events, and their answers are
     * saved as their RSVP. All or nothing.
     *
     * Errors: not_found, already_approved, already_reviewed, invitation_missing,
     * event_full, email_in_use, already_invited, answers_outdated (with
     * `message`: which answer no longer fits) and *_failed for failed writes.
     *
     * @param int $id Request ID.
     * @return array{success:bool, invitee_id?:int, error?:string, message?:string}
     */
    public static function approve(int $id): array
    {
        global $wpdb;

        $request = self::find($id);
        if (!$request) {
            return ['success' => false, 'error' => 'not_found'];
        }

        // Only pending requests may be approved.
        if (!$request->isPending()) {
            return ['success' => false, 'error' => $request->status === self::STATUS_APPROVED ? 'already_approved' : 'already_reviewed'];
        }

        $resolver = new RsvpBundleResolver();
        $code     = $request->invitationGroupId ? QrCode::findForGroup($request->invitationGroupId)?->confirmationCode : null;
        $bundle   = $code !== null ? $resolver->resolve($code) : null;

        if ($bundle === null || $bundle->rootGroup->id !== $request->invitationGroupId) {
            return ['success' => false, 'error' => 'invitation_missing'];
        }

        $wpdb->query('START TRANSACTION');

        // Locks come first, in the order every other writer takes them: the
        // invitation's groups (an RSVP being saved right now), then the request
        // (a second approval, a denial or the guest cancelling).
        (new RsvpBundleWriter())->lockGroups($bundle);

        $riarTable = DatabaseManager::requestedInviteeAddOnsTable();
        $lockedId  = $wpdb->get_var($wpdb->prepare(
            "SELECT id FROM {$riarTable} WHERE id = %d AND status = %s FOR UPDATE",
            $id,
            self::STATUS_PENDING
        ));

        $result = $lockedId === null
            ? ['success' => false, 'error' => 'already_reviewed']
            : self::approveLocked($id, $resolver, $bundle);

        if (!$result['success']) {
            $wpdb->query('ROLLBACK');
            return $result;
        }

        if ($wpdb->query('COMMIT') === false) {
            $wpdb->query('ROLLBACK');
            return ['success' => false, 'error' => 'update_failed'];
        }

        EimChangeEvent::dispatch(EimChangeEvent::TYPE_REQUESTED_ADD_ON, EimChangeEvent::EDITED, self::find($id));

        return $result;
    }

    /**
     * approve()'s writes. The caller holds the locks and rolls back on failure.
     *
     * @return array{success:bool, invitee_id?:int, error?:string, message?:string}
     */
    private static function approveLocked(int $id, RsvpBundleResolver $resolver, RsvpBundle $bundle): array
    {
        global $wpdb;

        $request = self::find($id); // re-read: an admin may have just corrected it
        $event   = $bundle->rootEvent;
        $group   = $bundle->rootGroup;

        if ($event->maxInvitees !== null) {
            $eventInviteesTable = DatabaseManager::eventInviteesTable();
            $currentCount       = (int) $wpdb->get_var($wpdb->prepare(
                "SELECT COUNT(*) FROM {$eventInviteesTable} WHERE event_id = %d FOR UPDATE",
                $event->id
            ));
            if ($currentCount >= $event->maxInvitees) {
                return ['success' => false, 'error' => 'event_full'];
            }
        }

        $person = self::resolveInvitee($request, $event->id);
        if (!isset($person['invitee_id'])) {
            return $person;
        }
        $inviteeId = $person['invitee_id'];

        // A one-person invitation has no connection group (ID 0).
        if ($request->connectionGroupId > 0
            && ConnectionGroup::find($request->connectionGroupId) !== null
            && !ConnectionGroup::addMember($request->connectionGroupId, $inviteeId)) {
            return ['success' => false, 'error' => 'connection_group_add_failed'];
        }

        // Adds them (pending) to the invitation and its inherited child
        // invitations, with the same position on each.
        if (!ChildEventInvitationSync::addMemberWithSync($group->id, $inviteeId, $event->id, withinTransaction: true)['success']) {
            return ['success' => false, 'error' => 'invitation_group_add_failed'];
        }

        if ($request->answers !== []) {
            $answers = new GuestRequestAnswers();
            $current = $resolver->resolve($bundle->code);
            $saved   = $current !== null
                ? $answers->apply($current, $request->answers, $inviteeId, $request->firstName, $request->lastName)
                : ['success' => false, 'errors' => []];

            if ($saved['errors'] !== []) {
                return ['success' => false, 'error' => 'answers_outdated', 'message' => implode(' ', array_unique(array_values($saved['errors'])))];
            }

            $fresh = $saved['success'] ? $resolver->resolve($bundle->code) : null;
            if ($fresh === null || !$answers->verify($fresh, $saved['plan'])) {
                return ['success' => false, 'error' => 'answers_failed'];
            }
        } elseif (!InvitationGroup::updateMemberRsvp($group->id, $inviteeId, InvitationGroup::RSVP_ATTENDING)) {
            return ['success' => false, 'error' => 'answers_failed'];
        }

        $updated = $wpdb->update(
            DatabaseManager::requestedInviteeAddOnsTable(),
            [
                'status'              => self::STATUS_APPROVED,
                'approved_invitee_id' => $inviteeId,
                'reviewed_at'         => current_time('mysql'),
            ],
            ['id' => $id]
        );

        return $updated === false
            ? ['success' => false, 'error' => 'update_failed']
            : ['success' => true, 'invitee_id' => $inviteeId];
    }

    /**
     * The invitee a request is for: a new one, or the existing profile when
     * the email and name both match someone who isn't on the event yet (who
     * then also gets any contact details they didn't have). Never
     * matched by a blank email (several invitees have none), and an email that
     * belongs to somebody else is refused rather than attaching that person.
     *
     * @return array{invitee_id?:int, success?:bool, error?:string}
     */
    private static function resolveInvitee(self $request, int $eventId): array
    {
        global $wpdb;

        if ($request->email !== '') {
            $inviteesTable = DatabaseManager::inviteesTable();
            $existingId    = (int) $wpdb->get_var(
                $wpdb->prepare("SELECT id FROM {$inviteesTable} WHERE email = %s ORDER BY id ASC LIMIT 1", $request->email)
            );
            $existing = $existingId > 0 ? Invitee::find($existingId) : null;

            if ($existing !== null) {
                if (mb_strtolower($existing->fullName()) !== mb_strtolower($request->fullName())) {
                    return ['success' => false, 'error' => 'email_in_use'];
                }
                if (Invitee::findForEvent($existing->id, $eventId) !== null) {
                    return ['success' => false, 'error' => 'already_invited'];
                }

                return self::addMissingDetails($existing, $request)
                    ? ['invitee_id' => $existing->id]
                    : ['success' => false, 'error' => 'update_failed'];
            }
        }

        $inviteeId = Invitee::create([
            'first_name'          => $request->firstName,
            'last_name'           => $request->lastName,
            'email'               => $request->email,
            'phone'               => $request->phone,
            'street_address'      => $request->streetAddress,
            'city'                => $request->city,
            'state'               => $request->state,
            'zip_code'            => $request->zipCode,
            'image_attachment_id' => $request->imageAttachmentId,
        ]);

        return $inviteeId ? ['invitee_id' => $inviteeId] : ['success' => false, 'error' => 'create_failed'];
    }

    /**
     * Gives an existing profile the details from the request that it has none
     * of. Nothing on it is replaced, and an address is taken only as a whole.
     */
    private static function addMissingDetails(Invitee $existing, self $request): bool
    {
        $details = [
            'phone'               => $existing->phone === '' ? $request->phone : '',
            'image_attachment_id' => $existing->imageAttachmentId === 0 ? $request->imageAttachmentId : 0,
        ];

        if ($existing->streetAddress . $existing->city . $existing->state . $existing->zipCode === '') {
            $details += [
                'street_address' => $request->streetAddress,
                'city'           => $request->city,
                'state'          => $request->state,
                'zip_code'       => $request->zipCode,
            ];
        }

        return Invitee::update($existing->id, array_filter($details, static fn(string|int $value): bool => $value !== '' && $value !== 0));
    }

    /**
     * Denies a pending request, keeping it in the list.
     *
     * @param int $id
     * @return bool False when it isn't pending (any more) or the write failed.
     */
    public static function deny(int $id): bool
    {
        return self::closePending($id, self::STATUS_DENIED);
    }

    /**
     * Cancels a pending request at its guest's wish. Their guest's photo is
     * deleted; the rest stays in the list for the admin.
     *
     * @param int $id
     * @param int $invitationGroupId The guest's own invitation; other invitations' requests are never touched.
     * @return bool False when it isn't theirs, isn't pending (any more) or the write failed.
     */
    public static function cancel(int $id, int $invitationGroupId): bool
    {
        if (!self::closePending($id, self::STATUS_CANCELLED, $invitationGroupId)) {
            return false;
        }

        $photo = self::find($id)?->imageAttachmentId ?? 0;
        if ($photo > 0 && self::update($id, ['image_attachment_id' => 0])) {
            GuestRequestPhoto::deleteIfUnused($photo);
        }

        return true;
    }

    private static function closePending(int $id, string $status, ?int $invitationGroupId = null): bool
    {
        global $wpdb;

        $where = ['id' => $id, 'status' => self::STATUS_PENDING];
        if ($invitationGroupId !== null) {
            $where['invitation_group_id'] = $invitationGroupId;
        }

        $ok = (int) $wpdb->update(
            DatabaseManager::requestedInviteeAddOnsTable(),
            ['status' => $status, 'reviewed_at' => current_time('mysql')],
            $where
        ) === 1;

        if ($ok) {
            EimChangeEvent::dispatch(EimChangeEvent::TYPE_REQUESTED_ADD_ON, EimChangeEvent::EDITED, self::find($id));
        }

        return $ok;
    }

    /**
     * Hard-deletes a request row.
     *
     * @param int $id
     * @return bool
     */
    public static function delete(int $id): bool
    {
        global $wpdb;

        $snapshot = self::find($id);
        $result   = $wpdb->delete(DatabaseManager::requestedInviteeAddOnsTable(), ['id' => $id]);
        $ok       = $result !== false;
        if ($ok && $snapshot !== null) {
            GuestRequestPhoto::deleteIfUnused($snapshot->imageAttachmentId);
            EimChangeEvent::dispatch(EimChangeEvent::TYPE_REQUESTED_ADD_ON, EimChangeEvent::DELETED, $snapshot);
        }
        return $ok;
    }

    /**
     * Deletes all add-on requests for a given event (called when deleting an event).
     *
     * @param int $eventId
     * @return void
     */
    public static function deleteForEvent(int $eventId): void
    {
        global $wpdb;

        $table  = DatabaseManager::requestedInviteeAddOnsTable();
        $photos = $wpdb->get_col($wpdb->prepare("SELECT image_attachment_id FROM {$table} WHERE event_id = %d AND image_attachment_id > 0", $eventId));

        $wpdb->delete($table, ['event_id' => $eventId], ['%d']);

        foreach ($photos as $photo) {
            GuestRequestPhoto::deleteIfUnused((int) $photo);
        }
    }

    /**
     * Creates the table if it does not already exist.
     *
     * Called at the top of RequestedInviteesPage::renderPage() as a safety guard
     * against silent dbDelta failures on upgrade.
     *
     * @return void
     */
    public static function maybeCreateTable(): void
    {
        global $wpdb;

        $table = DatabaseManager::requestedInviteeAddOnsTable();
        if ((string) $wpdb->get_var("SHOW TABLES LIKE '{$table}'") === $table) {
            return;
        }

        $charset = $wpdb->get_charset_collate();

        $sql = "CREATE TABLE {$table} (
            id                   BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
            connection_group_id  BIGINT(20) UNSIGNED NOT NULL,
            event_id             BIGINT(20) UNSIGNED NULL DEFAULT NULL,
            invitation_group_id  BIGINT(20) UNSIGNED NULL DEFAULT NULL,
            first_name           VARCHAR(100)        NOT NULL,
            last_name            VARCHAR(100)        NOT NULL,
            email                VARCHAR(255)        NOT NULL,
            phone                VARCHAR(40)         NOT NULL DEFAULT '',
            street_address       VARCHAR(255)        NOT NULL DEFAULT '',
            city                 VARCHAR(100)        NOT NULL DEFAULT '',
            state                VARCHAR(50)         NOT NULL DEFAULT '',
            zip_code             VARCHAR(20)         NOT NULL DEFAULT '',
            image_attachment_id  BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
            notes                TEXT,
            answers              LONGTEXT            NULL DEFAULT NULL,
            status               VARCHAR(10)         NOT NULL DEFAULT 'pending',
            approved_invitee_id  BIGINT(20) UNSIGNED NULL DEFAULT NULL,
            reviewed_at          DATETIME            NULL DEFAULT NULL,
            created_at           DATETIME            NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at           DATETIME            NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY connection_group_id (connection_group_id),
            KEY event_id (event_id),
            KEY invitation_group_id (invitation_group_id),
            KEY status (status)
        ) ENGINE=InnoDB {$charset};";

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        dbDelta($sql);
    }

    // -------------------------------------------------------------------------
    // Private helpers
    // -------------------------------------------------------------------------

    /** Who asked, as shown and sorted by in the admin lists. */
    private const REQUESTED_BY_SQL = "COALESCE(NULLIF(cg.name, ''), TRIM(CONCAT(p.first_name, ' ', p.last_name)), '')";

    private static function selectSql(): string
    {
        return 'SELECT r.*, COALESCE(cg.name, \'\') AS connection_group_name, e.name AS event_name,
                       ' . self::REQUESTED_BY_SQL . ' AS requested_by, g.primary_invitee_id
                FROM ' . DatabaseManager::requestedInviteeAddOnsTable() . ' r
                LEFT JOIN ' . DatabaseManager::inviteeConnectionGroupsTable() . ' cg ON cg.id = r.connection_group_id
                LEFT JOIN ' . DatabaseManager::eventsTable() . ' e ON e.id = r.event_id
                LEFT JOIN ' . DatabaseManager::invitationGroupsTable() . ' g ON g.id = r.invitation_group_id
                LEFT JOIN ' . DatabaseManager::inviteesTable() . ' p ON p.id = g.primary_invitee_id';
    }

    /**
     * @param string $where Trusted SQL condition on the request row (r).
     * @return self[]
     */
    private static function listWhere(string $where, string $search, string $sort, string $order, string $field): array
    {
        global $wpdb;

        $sortColumn = match ($sort) {
            'first_name', 'last_name', 'email', 'phone', 'status' => 'r.' . $sort,
            'connection_group_name' => self::REQUESTED_BY_SQL,
            'event_name'            => 'e.name',
            default                 => 'r.created_at',
        };
        $direction = strtolower($order) === 'asc' ? 'ASC' : 'DESC';

        if ($search !== '') {
            $columns = match ($field) {
                'first_name', 'last_name', 'email', 'phone', 'status' => ['r.' . $field],
                'connection_group' => [self::REQUESTED_BY_SQL],
                'event'            => ['e.name'],
                default            => ['r.first_name', 'r.last_name', "CONCAT(r.first_name, ' ', r.last_name)", 'r.email', 'r.phone', self::REQUESTED_BY_SQL, 'e.name'],
            };
            $like   = '%' . $wpdb->esc_like($search) . '%';
            $where .= ' AND (' . implode(' OR ', array_map(
                static fn(string $column): string => $column . $wpdb->prepare(' LIKE %s', $like),
                $columns
            )) . ')';
        }

        $rows = $wpdb->get_results(self::selectSql() . " WHERE {$where} ORDER BY {$sortColumn} {$direction}, r.id {$direction}"); // phpcs:ignore

        return array_map(static fn(object $r) => self::fromRow($r), $rows ?? []);
    }

    private static function fromRow(object $row): self
    {
        return new self(
            id:                  (int) $row->id,
            connectionGroupId:   (int) $row->connection_group_id,
            connectionGroupName: (string) ($row->connection_group_name ?? ''),
            eventId:             isset($row->event_id) && $row->event_id !== null ? (int) $row->event_id : null,
            eventName:           isset($row->event_name) && $row->event_name !== null ? (string) $row->event_name : null,
            invitationGroupId:   isset($row->invitation_group_id) && $row->invitation_group_id !== null ? (int) $row->invitation_group_id : null,
            firstName:           (string) $row->first_name,
            lastName:            (string) $row->last_name,
            email:               (string) $row->email,
            phone:               (string) $row->phone,
            streetAddress:       (string) $row->street_address,
            city:                (string) $row->city,
            state:               (string) $row->state,
            zipCode:             (string) $row->zip_code,
            imageAttachmentId:   (int) $row->image_attachment_id,
            notes:               (string) ($row->notes ?? ''),
            status:              (string) $row->status,
            approvedInviteeId:   isset($row->approved_invitee_id) && $row->approved_invitee_id !== null ? (int) $row->approved_invitee_id : null,
            reviewedAt:          isset($row->reviewed_at) ? (string) $row->reviewed_at : null,
            createdAt:           (string) $row->created_at,
            answers:             self::decodeAnswers($row->answers ?? null),
            requestedBy:         (string) ($row->requested_by ?? ''),
            primaryInviteeId:    isset($row->primary_invitee_id) ? (int) $row->primary_invitee_id : null,
        );
    }

    /** @return array<string,mixed> */
    private static function decodeAnswers(?string $json): array
    {
        $answers = $json !== null && $json !== '' ? json_decode($json, true) : null;

        return is_array($answers) ? $answers : [];
    }
}
