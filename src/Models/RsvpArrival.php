<?php

declare(strict_types=1);

namespace EventsInviteManager\Models;

if (!defined('ABSPATH')) exit;

use EventsInviteManager\Database\DatabaseManager;

/**
 * One person's anticipated first arrival for a parent invitation's family of
 * events (the wedding weekend), collected once and shared by the parent event
 * and every child event.
 *
 * Scope: a row belongs to one invitee within one root (parent or standalone)
 * event's invitation group — see DatabaseManager::rsvpArrivalsTableSql(). It
 * is never looked up by invitee alone, so an unrelated future invitation of
 * the same person starts with no arrival.
 *
 * Values:
 *   - STATUS_UNANSWERED: no row; the guest hasn't said (the field is optional).
 *   - STATUS_UNKNOWN:    the guest said they don't know yet.
 *   - STATUS_DATE:       date known, time not known.
 *   - STATUS_DATETIME:   date and local time known, in `timezone`.
 *
 * Dates and times are local to the event's time zone (wall-clock values, as
 * a guest would read them on their itinerary), not UTC.
 */
final class RsvpArrival
{
    public const STATUS_UNANSWERED = 'unanswered';
    public const STATUS_UNKNOWN    = 'unknown';
    public const STATUS_DATE       = 'date';
    public const STATUS_DATETIME   = 'datetime';

    /** How many days before the family's first event an arrival may be. */
    public const EARLIEST_DAYS_BEFORE = 6;

    /** How many days after the family's last event an arrival may be. */
    public const LATEST_DAYS_AFTER = 6;

    public function __construct(
        public readonly int     $id,
        public readonly int     $eventId,
        public readonly int     $invitationGroupId,
        public readonly int     $inviteeId,
        public readonly ?string $arrivalDate,
        public readonly ?string $arrivalTime,
        public readonly bool    $isUnknown,
        public readonly string  $timezone,
        public readonly string  $updatedAt,
    ) {}

    // -------------------------------------------------------------------------
    // Queries
    // -------------------------------------------------------------------------

    /**
     * Arrivals for one root invitation group, keyed by invitee ID.
     *
     * @param int $invitationGroupId
     * @return array<int, self>
     */
    public static function forGroup(int $invitationGroupId): array
    {
        global $wpdb;

        DatabaseManager::maybeCreateRsvpArrivalsTable();

        $table = DatabaseManager::rsvpArrivalsTable();
        $rows  = $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM {$table} WHERE invitation_group_id = %d", // phpcs:ignore
            $invitationGroupId
        ));

        $byInvitee = [];
        foreach ($rows ?? [] as $row) {
            $arrival = self::fromRow($row);
            $byInvitee[$arrival->inviteeId] = $arrival;
        }

        return $byInvitee;
    }

    /**
     * Arrivals for every invitation group of a root event, keyed by
     * invitation group ID, then invitee ID. Used by admin views and exports.
     *
     * @param int $eventId Root (parent or standalone) event ID.
     * @return array<int, array<int, self>>
     */
    public static function forEvent(int $eventId): array
    {
        global $wpdb;

        DatabaseManager::maybeCreateRsvpArrivalsTable();

        $table = DatabaseManager::rsvpArrivalsTable();
        $rows  = $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM {$table} WHERE event_id = %d", // phpcs:ignore
            $eventId
        ));

        $map = [];
        foreach ($rows ?? [] as $row) {
            $arrival = self::fromRow($row);
            $map[$arrival->invitationGroupId][$arrival->inviteeId] = $arrival;
        }

        return $map;
    }

    // -------------------------------------------------------------------------
    // Mutations (callers own the transaction)
    // -------------------------------------------------------------------------

    /**
     * Inserts or replaces one person's arrival.
     *
     * @param int         $eventId           Root event ID.
     * @param int         $invitationGroupId Root event's invitation group ID.
     * @param int         $inviteeId
     * @param array{status:string,date:?string,time:?string} $value A value from normalize().
     * @param string      $timezone          Event time zone the date/time is local to.
     * @return bool
     */
    public static function save(int $eventId, int $invitationGroupId, int $inviteeId, array $value, string $timezone): bool
    {
        global $wpdb;

        DatabaseManager::maybeCreateRsvpArrivalsTable();

        if ($value['status'] === self::STATUS_UNANSWERED) {
            return self::delete($invitationGroupId, $inviteeId);
        }

        $isUnknown = $value['status'] === self::STATUS_UNKNOWN;
        $date      = $isUnknown ? null : $value['date'];
        $time      = $isUnknown || $value['status'] !== self::STATUS_DATETIME ? null : $value['time'] . ':00';
        $table     = DatabaseManager::rsvpArrivalsTable();

        // One statement, so a concurrent save can't create a duplicate row.
        $result = $wpdb->query($wpdb->prepare(
            "INSERT INTO {$table} (event_id, invitation_group_id, invitee_id, arrival_date, arrival_time, is_unknown, timezone)
             VALUES (%d, %d, %d, " . ($date === null ? 'NULL' : '%s') . ', ' . ($time === null ? 'NULL' : '%s') . ", %d, %s)
             ON DUPLICATE KEY UPDATE event_id = VALUES(event_id), arrival_date = VALUES(arrival_date),
                 arrival_time = VALUES(arrival_time), is_unknown = VALUES(is_unknown), timezone = VALUES(timezone)", // phpcs:ignore
            ...array_values(array_filter(
                [$eventId, $invitationGroupId, $inviteeId, $date, $time, $isUnknown ? 1 : 0, $timezone],
                static fn($v): bool => $v !== null
            ))
        ));

        return $result !== false;
    }

    /**
     * Clears one person's arrival (back to "unanswered").
     */
    public static function delete(int $invitationGroupId, int $inviteeId): bool
    {
        global $wpdb;

        DatabaseManager::maybeCreateRsvpArrivalsTable();

        return $wpdb->delete(
            DatabaseManager::rsvpArrivalsTable(),
            ['invitation_group_id' => $invitationGroupId, 'invitee_id' => $inviteeId],
            ['%d', '%d']
        ) !== false;
    }

    /** Removes every arrival of an invitation group (group deleted). */
    public static function deleteForGroup(int $invitationGroupId): bool
    {
        global $wpdb;

        DatabaseManager::maybeCreateRsvpArrivalsTable();

        return $wpdb->delete(DatabaseManager::rsvpArrivalsTable(), ['invitation_group_id' => $invitationGroupId], ['%d']) !== false;
    }

    /** Removes every arrival recorded for a root event (event deleted). */
    public static function deleteForEvent(int $eventId): bool
    {
        global $wpdb;

        DatabaseManager::maybeCreateRsvpArrivalsTable();

        return $wpdb->delete(DatabaseManager::rsvpArrivalsTable(), ['event_id' => $eventId], ['%d']) !== false;
    }

    /** Removes an invitee's arrivals everywhere (invitee deleted). */
    public static function deleteForInvitee(int $inviteeId): bool
    {
        global $wpdb;

        DatabaseManager::maybeCreateRsvpArrivalsTable();

        return $wpdb->delete(DatabaseManager::rsvpArrivalsTable(), ['invitee_id' => $inviteeId], ['%d']) !== false;
    }

    // -------------------------------------------------------------------------
    // Validation
    // -------------------------------------------------------------------------

    /**
     * Validates a submitted arrival. The same rules are mirrored by the
     * theme's guest form (it reads the window from the API).
     *
     * Accepted input: `status` one of the STATUS_* values; `date` as Y-m-d;
     * `time` as H:i (24-hour). A time without a date is rejected, as is a
     * date outside [$minDate, $maxDate]. "unknown" and "unanswered" ignore
     * any date/time sent with them.
     *
     * @param mixed  $input
     * @param string $minDate Y-m-d, inclusive.
     * @param string $maxDate Y-m-d, inclusive.
     * @return array{value: ?array{status:string,date:?string,time:?string}, errors: array<string,string>}
     */
    public static function normalize(mixed $input, string $minDate, string $maxDate): array
    {
        if (!is_array($input)) {
            return ['value' => null, 'errors' => ['arrival' => 'Arrival details were not understood.']];
        }

        $status = is_string($input['status'] ?? null) ? $input['status'] : '';
        $date   = is_string($input['date'] ?? null) ? trim($input['date']) : '';
        $time   = is_string($input['time'] ?? null) ? trim($input['time']) : '';

        if ($status === self::STATUS_UNANSWERED || $status === self::STATUS_UNKNOWN) {
            return ['value' => ['status' => $status, 'date' => null, 'time' => null], 'errors' => []];
        }

        if ($status !== self::STATUS_DATE && $status !== self::STATUS_DATETIME) {
            return ['value' => null, 'errors' => ['arrival' => 'Choose an arrival date and time, or "Not sure when yet".']];
        }

        $errors = [];

        if (!self::isValidDate($date)) {
            $errors['arrival_date'] = 'Enter the arrival date as YYYY-MM-DD.';
        } elseif ($date < $minDate || $date > $maxDate) {
            $errors['arrival_date'] = sprintf('Choose a date between %s and %s.', self::displayDate($minDate), self::displayDate($maxDate));
        }

        if ($status === self::STATUS_DATETIME) {
            if (!preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $time)) {
                $errors['arrival_time'] = 'Enter the arrival time as HH:MM, or leave it blank.';
            }
        } else {
            $time = '';
        }

        if (!empty($errors)) {
            return ['value' => null, 'errors' => $errors];
        }

        return [
            'value'  => ['status' => $status, 'date' => $date, 'time' => $status === self::STATUS_DATETIME ? $time : null],
            'errors' => [],
        ];
    }

    /**
     * The API representation (also what the theme renders).
     *
     * @return array{status:string,date:?string,time:?string,timezone:string,updated_at:?string}
     */
    public static function payload(?self $arrival, string $fallbackTimezone): array
    {
        if ($arrival === null) {
            return ['status' => self::STATUS_UNANSWERED, 'date' => null, 'time' => null, 'timezone' => $fallbackTimezone, 'updated_at' => null];
        }

        return [
            'status'     => $arrival->status(),
            'date'       => $arrival->isUnknown ? null : $arrival->arrivalDate,
            'time'       => $arrival->isUnknown || $arrival->arrivalTime === null ? null : substr($arrival->arrivalTime, 0, 5),
            'timezone'   => $arrival->timezone !== '' ? $arrival->timezone : $fallbackTimezone,
            'updated_at' => $arrival->updatedAt,
        ];
    }

    public function status(): string
    {
        if ($this->isUnknown || $this->arrivalDate === null) {
            return self::STATUS_UNKNOWN;
        }

        return $this->arrivalTime === null ? self::STATUS_DATE : self::STATUS_DATETIME;
    }

    /**
     * Human-readable value for admin screens and exports, e.g.
     * "Fri, Jun 11, 2027 at 3:30 PM (America/Denver)", "Fri, Jun 11, 2027 (time not known)", "Not sure when yet".
     */
    public function label(): string
    {
        return match ($this->status()) {
            self::STATUS_UNKNOWN  => 'Not sure when yet',
            self::STATUS_DATE     => self::displayDate((string) $this->arrivalDate) . ' (time not known)',
            default               => self::displayDate((string) $this->arrivalDate) . ' at '
                . date('g:i A', (int) strtotime('2000-01-01 ' . $this->arrivalTime))
                . ($this->timezone !== '' ? ' (' . $this->timezone . ')' : ''),
        };
    }

    // -------------------------------------------------------------------------
    // Helpers
    // -------------------------------------------------------------------------

    public static function isValidDate(string $date): bool
    {
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $date, $m)) {
            return false;
        }

        return checkdate((int) $m[2], (int) $m[3], (int) $m[1]);
    }

    private static function displayDate(string $date): string
    {
        $timestamp = strtotime($date . ' 00:00:00 UTC');

        return $timestamp === false ? $date : gmdate('D, M j, Y', $timestamp);
    }

    private static function fromRow(object $row): self
    {
        return new self(
            id:                (int) $row->id,
            eventId:           (int) $row->event_id,
            invitationGroupId: (int) $row->invitation_group_id,
            inviteeId:         (int) $row->invitee_id,
            arrivalDate:       $row->arrival_date !== null && $row->arrival_date !== '' ? (string) $row->arrival_date : null,
            arrivalTime:       $row->arrival_time !== null && $row->arrival_time !== '' ? (string) $row->arrival_time : null,
            isUnknown:         (bool) $row->is_unknown,
            timezone:          (string) ($row->timezone ?? ''),
            updatedAt:         (string) ($row->updated_at ?? ''),
        );
    }
}
