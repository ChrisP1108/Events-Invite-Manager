<?php

declare(strict_types=1);

namespace EventsInviteManager\Models;

if (!defined('ABSPATH')) exit;

use EventsInviteManager\Database\DatabaseManager;
use EventsInviteManager\Services\GuestText;

/**
 * Where one person will stay for a parent invitation's family of events,
 * chosen from the lodging options of the family's lodging event (normally
 * the parent). Collected once per person, like RsvpArrival, so a guest who
 * only attends a child event is asked too, and people on one invitation can
 * stay in different places.
 *
 * Choices: CHOICE_LODGING (one of the event's lodging options), CHOICE_OTHER
 * (with free-text details) or CHOICE_UNDISCLOSED.
 *
 * The plugin's per-event lodging columns on invitation members are still
 * written for people attending the lodging event (see RsvpBundleController),
 * so the existing RSVP flow, admin views and exports keep working.
 */
final class RsvpStay
{
    public const CHOICE_LODGING     = 'lodging';
    public const CHOICE_OTHER       = 'other';
    public const CHOICE_UNDISCLOSED = 'undisclosed';

    public const DETAILS_MAX = 500;

    public function __construct(
        public readonly int     $id,
        public readonly int     $eventId,
        public readonly int     $invitationGroupId,
        public readonly int     $inviteeId,
        public readonly int     $lodgingEventId,
        public readonly string  $choice,
        public readonly ?int    $lodgingId,
        public readonly string  $details,
        public readonly string  $updatedAt,
    ) {}

    /**
     * @return array<int, self> Keyed by invitee ID.
     */
    public static function forGroup(int $invitationGroupId): array
    {
        global $wpdb;

        DatabaseManager::maybeCreateRsvpStaysTable();

        $rows = $wpdb->get_results($wpdb->prepare(
            'SELECT * FROM ' . DatabaseManager::rsvpStaysTable() . ' WHERE invitation_group_id = %d', // phpcs:ignore
            $invitationGroupId
        ));

        $map = [];
        foreach ($rows ?? [] as $row) {
            $stay = self::fromRow($row);
            $map[$stay->inviteeId] = $stay;
        }

        return $map;
    }

    /**
     * @param array{choice: string, lodging_id: ?int, details: string} $value From normalize().
     */
    public static function save(int $eventId, int $invitationGroupId, int $inviteeId, int $lodgingEventId, array $value): bool
    {
        global $wpdb;

        DatabaseManager::maybeCreateRsvpStaysTable();

        $table  = DatabaseManager::rsvpStaysTable();
        $result = $wpdb->query($wpdb->prepare(
            "INSERT INTO {$table} (event_id, invitation_group_id, invitee_id, lodging_event_id, choice, lodging_id, details)
             VALUES (%d, %d, %d, %d, %s, " . ($value['lodging_id'] === null ? 'NULL' : '%d') . ", %s)
             ON DUPLICATE KEY UPDATE event_id = VALUES(event_id), lodging_event_id = VALUES(lodging_event_id),
                 choice = VALUES(choice), lodging_id = VALUES(lodging_id), details = VALUES(details)", // phpcs:ignore
            ...array_values(array_filter(
                [$eventId, $invitationGroupId, $inviteeId, $lodgingEventId, $value['choice'], $value['lodging_id'], $value['details']],
                static fn($v): bool => $v !== null
            ))
        ));

        return $result !== false;
    }

    public static function delete(int $invitationGroupId, int $inviteeId): bool
    {
        global $wpdb;

        DatabaseManager::maybeCreateRsvpStaysTable();

        return $wpdb->delete(DatabaseManager::rsvpStaysTable(), ['invitation_group_id' => $invitationGroupId, 'invitee_id' => $inviteeId], ['%d', '%d']) !== false;
    }

    public static function deleteForGroup(int $invitationGroupId): bool
    {
        global $wpdb;

        DatabaseManager::maybeCreateRsvpStaysTable();

        return $wpdb->delete(DatabaseManager::rsvpStaysTable(), ['invitation_group_id' => $invitationGroupId], ['%d']) !== false;
    }

    public static function deleteForEvent(int $eventId): bool
    {
        global $wpdb;

        DatabaseManager::maybeCreateRsvpStaysTable();

        return $wpdb->delete(DatabaseManager::rsvpStaysTable(), ['event_id' => $eventId], ['%d']) !== false;
    }

    public static function deleteForInvitee(int $inviteeId): bool
    {
        global $wpdb;

        DatabaseManager::maybeCreateRsvpStaysTable();

        return $wpdb->delete(DatabaseManager::rsvpStaysTable(), ['invitee_id' => $inviteeId], ['%d']) !== false;
    }

    /**
     * Validates a submitted stay: `choice` is "lodging:{id}" (an option of the
     * lodging event), "other" (optional `details`) or "undisclosed".
     *
     * @param mixed $input
     * @param int[] $validLodgingIds
     * @return array{value: ?array{choice: string, lodging_id: ?int, details: string}, errors: array<string,string>}
     */
    public static function normalize(mixed $input, array $validLodgingIds): array
    {
        $choice  = is_array($input) && is_string($input['choice'] ?? null) ? trim($input['choice']) : '';
        $details = is_array($input) && isset($input['details']) ? GuestText::clean($input['details']) : '';

        if ($choice === self::CHOICE_UNDISCLOSED) {
            return ['value' => ['choice' => $choice, 'lodging_id' => null, 'details' => ''], 'errors' => []];
        }

        if ($choice === self::CHOICE_OTHER) {
            if (mb_strlen($details) > self::DETAILS_MAX) {
                return ['value' => null, 'errors' => ['stay' => sprintf('Please keep the details under %d characters.', self::DETAILS_MAX)]];
            }

            return ['value' => ['choice' => $choice, 'lodging_id' => null, 'details' => $details], 'errors' => []];
        }

        if (preg_match('/^lodging:(\d+)$/', $choice, $m) && in_array((int) $m[1], $validLodgingIds, true)) {
            return ['value' => ['choice' => self::CHOICE_LODGING, 'lodging_id' => (int) $m[1], 'details' => ''], 'errors' => []];
        }

        return ['value' => null, 'errors' => ['stay' => 'Choose where this guest will stay, Other, or Prefer not to disclose.']];
    }

    /** The client-facing choice key: "lodging:3", "other" or "undisclosed". */
    public function choiceKey(): string
    {
        return $this->choice === self::CHOICE_LODGING ? 'lodging:' . (int) $this->lodgingId : $this->choice;
    }

    /**
     * The member-row lodging columns this stay corresponds to.
     *
     * @return array<string,mixed>
     */
    public function memberLodgingExtras(): array
    {
        return [
            'lodging_id'           => $this->choice === self::CHOICE_LODGING ? $this->lodgingId : null,
            'lodging_is_other'     => $this->choice === self::CHOICE_OTHER,
            'lodging_undisclosed'  => $this->choice === self::CHOICE_UNDISCLOSED,
            'lodging_confirmed_at' => current_time('mysql'),
        ];
    }

    /**
     * Readable label, e.g. "Hotel Thaynes", "Other: an Airbnb", "Prefer not to disclose".
     *
     * @param array<int, string> $lodgingNames eim_event_lodging id => name.
     */
    public function label(array $lodgingNames = []): string
    {
        return match ($this->choice) {
            self::CHOICE_OTHER       => $this->details !== '' ? 'Other: ' . $this->details : 'Other',
            self::CHOICE_UNDISCLOSED => 'Prefer not to disclose',
            default                  => $lodgingNames[(int) $this->lodgingId] ?? 'Unavailable lodging option',
        };
    }

    private static function fromRow(object $row): self
    {
        return new self(
            id:                (int) $row->id,
            eventId:           (int) $row->event_id,
            invitationGroupId: (int) $row->invitation_group_id,
            inviteeId:         (int) $row->invitee_id,
            lodgingEventId:    (int) $row->lodging_event_id,
            choice:            (string) $row->choice,
            lodgingId:         $row->lodging_id !== null ? (int) $row->lodging_id : null,
            details:           (string) ($row->details ?? ''),
            updatedAt:         (string) ($row->updated_at ?? ''),
        );
    }
}
