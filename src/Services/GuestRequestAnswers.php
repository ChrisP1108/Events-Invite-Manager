<?php

declare(strict_types=1);

namespace EventsInviteManager\Services;

if (!defined('ABSPATH')) exit;

use EventsInviteManager\Models\Event;
use EventsInviteManager\Models\EventLodging;
use EventsInviteManager\Models\InvitationGroup;
use EventsInviteManager\Models\Invitee;
use EventsInviteManager\Models\MenuItem;
use EventsInviteManager\Models\RsvpArrival;
use EventsInviteManager\Models\RsvpStay;

/**
 * The RSVP answers sent with an additional guest request.
 *
 * A requested guest isn't an invitee until an admin approves them, so their
 * answers wait on the request row (RequestedInviteeAddOn::$answers) and are
 * saved as their RSVP at approval. Both times they go through the combined
 * RSVP's own rules (RsvpBundleWriter), by way of a "solo" bundle: the
 * invitation's events with only this one person on them.
 *
 * Stored shape (from normalize()):
 *
 *   {
 *     "events": [{ "event_id": 4, "attending": true, "food_option_id": 5,
 *                  "beverage_option_id": 9, "dietary_notes": "", "is_vegetarian": false,
 *                  "is_gluten_free": false }],
 *     "arrival": { "status": "datetime", "date": "2027-06-11", "time": "15:30" } | null,
 *     "stay": { "event_id": 4, "choice": "lodging:3", "details": "" } | null
 *   }
 */
final class GuestRequestAnswers
{
    /** Stands in for the invitee ID while the guest has none (a valid ID no invitee will have). */
    public const PLACEHOLDER_ID = 2147483647;

    private const EVENT_FIELDS = [
        'food_option_id', 'beverage_option_id', 'dietary_notes', 'is_vegetarian', 'is_gluten_free',
        'lodging_id', 'lodging_is_other', 'lodging_undisclosed',
    ];

    private RsvpBundleWriter $writer;

    public function __construct(?RsvpBundleWriter $writer = null)
    {
        $this->writer = $writer ?? new RsvpBundleWriter();
    }

    /**
     * The invitation's events with one unanswered person on them.
     *
     * @param bool $ignoreWindow True at approval: the answers were given while RSVPs were open.
     */
    public static function soloBundle(
        RsvpBundle $bundle,
        int $inviteeId = self::PLACEHOLDER_ID,
        string $firstName = '',
        string $lastName = '',
        bool $ignoreWindow = false
    ): RsvpBundle {
        $guest = Invitee::fromPublicRow((object) [
            'id'                     => $inviteeId,
            'first_name'             => $firstName,
            'last_name'              => $lastName,
            'email'                  => '',
            'invitation_rsvp_status' => InvitationGroup::RSVP_PENDING,
        ]);

        $entries = array_map(static function (array $entry) use ($guest, $ignoreWindow): array {
            $flow = $entry['flow'];

            $entry['flow'] = new RsvpFlowResult(
                success:              true,
                nextAction:           RsvpFlowResult::ACTION_RSVP_REQUIRED,
                event:                $entry['event'],
                group:                $entry['group'],
                members:              [$guest],
                requiresLodging:      $flow->requiresLodging,
                requiresFood:         $flow->requiresFood,
                requiresBeverage:     $flow->requiresBeverage,
                dashboardUrl:         $flow->dashboardUrl,
                message:              null,
                rsvpStartPending:     !$ignoreWindow && $flow->rsvpStartPending,
                rsvpBeforeStartUrl:   $flow->rsvpBeforeStartUrl,
                rsvpDeadlinePassed:   !$ignoreWindow && $flow->rsvpDeadlinePassed,
                rsvpAfterDeadlineUrl: $flow->rsvpAfterDeadlineUrl,
            );

            return $entry;
        }, $bundle->entries);

        return new RsvpBundle(
            code:        $bundle->code,
            rootEvent:   $bundle->rootEvent,
            rootGroup:   $bundle->rootGroup,
            entries:     $entries,
            unavailable: $bundle->unavailable,
            arrivals:    [],
            stays:       [],
        );
    }

    /**
     * Validates submitted answers (the events/arrivals/stays of a
     * POST /rsvp-bundle body, for PLACEHOLDER_ID) and returns the stored shape.
     *
     * @param array{events: mixed, arrivals: mixed, stays: mixed} $input
     * @return array{errors: array<string,string>, answers: array<string,mixed>}
     */
    public function normalize(RsvpBundle $solo, array $input): array
    {
        $plan   = $this->writer->plan($solo, ['events' => $input['events'], 'arrivals' => $input['arrivals'], 'stays' => $input['stays'], 'notes' => null]);
        $errors = $plan['errors'];
        $events = [];
        $anyAttending = false;

        // In date order, like the RSVP form and the dashboard: these are listed as stored.
        foreach ($solo->chronologicalEntries() as $entry) {
            $event = $entry['event'];
            $write = $plan['members'][$event->id][self::PLACEHOLDER_ID] ?? null;

            if ($write === null) {
                if (!self::hasErrorFor($errors, 'events.' . $event->id)) {
                    $errors['events.' . $event->id] = sprintf('Choose whether this guest is coming to %s.', $event->name);
                }
                continue;
            }

            $attending    = $write['status'] === InvitationGroup::RSVP_ATTENDING;
            $anyAttending = $anyAttending || $attending;
            $answer       = ['event_id' => $event->id, 'attending' => $attending];

            if ($attending) {
                $answer += array_intersect_key(
                    $write['extras'] + ($plan['lodging'][$event->id]['selection'] ?? []),
                    array_flip(self::EVENT_FIELDS)
                );
            }

            $events[] = $answer;
        }

        if ($errors === [] && !$anyAttending) {
            $errors['events.' . $solo->rootEvent->id] = 'Choose at least one event for this guest.';
        }

        $stay      = $plan['stays'][self::PLACEHOLDER_ID] ?? null;
        $stayEntry = $solo->stayEntry();

        return [
            'errors'  => $errors,
            'answers' => [
                'events'  => $events,
                'arrival' => $plan['arrivals'][self::PLACEHOLDER_ID] ?? null,
                'stay'    => $stay !== null && $stayEntry !== null ? [
                    'event_id' => $stayEntry['event']->id,
                    'choice'   => $stay['choice'] === RsvpStay::CHOICE_LODGING ? 'lodging:' . (int) $stay['lodging_id'] : $stay['choice'],
                    'details'  => $stay['details'],
                ] : null,
            ],
        ];
    }

    /**
     * Saves stored answers as the RSVP of a guest who has just been added to
     * the invitation. The caller owns the transaction (and has locked the
     * invitation's groups).
     *
     * Events the invitation no longer has are skipped; ones it has gained
     * since the request stay unanswered.
     *
     * @param array<string,mixed> $answers
     * @return array{success: bool, errors: array<string,string>, plan: array<string,mixed>} `errors` when an
     *         answer no longer fits, e.g. their hotel was taken off the list.
     */
    public function apply(RsvpBundle $bundle, array $answers, int $inviteeId, string $firstName, string $lastName): array
    {
        $solo = self::soloBundle($bundle, $inviteeId, $firstName, $lastName, ignoreWindow: true);
        $plan = $this->writer->plan($solo, self::toBundleInput($solo, $answers, $inviteeId));

        if ($plan['errors'] !== []) {
            return ['success' => false, 'errors' => $plan['errors'], 'plan' => $plan];
        }

        // An event's shared lodging choice is written to everyone attending;
        // this is one person's answer, so it belongs on their row only.
        foreach ($plan['lodging'] as $eventId => $lodging) {
            if ($lodging['selection'] !== null && isset($plan['members'][$eventId][$inviteeId])) {
                $plan['members'][$eventId][$inviteeId]['extras'] += $lodging['selection'];
            }
            $plan['lodging'][$eventId] = ['selection' => null, 'booked' => null, 'notes' => null];
        }

        return ['success' => $this->writer->apply($solo, $plan), 'errors' => [], 'plan' => $plan];
    }

    /** Whether what apply() planned is stored, on a fresh read of the invitation. */
    public function verify(RsvpBundle $fresh, array $plan): bool
    {
        return $this->writer->verify($fresh, $plan);
    }

    /**
     * Readable answers for the admin screens and the notice email. Plain
     * text: escape it when printing.
     *
     * @param array<string,mixed> $answers
     * @return array<int, array{label: string, value: string}>
     */
    public static function summary(array $answers): array
    {
        $rows         = [];
        $notes        = [];
        $restrictions = [];
        $timezone     = '';

        foreach ($answers['events'] ?? [] as $answer) {
            $event = Event::find((int) ($answer['event_id'] ?? 0));
            $name  = $event?->name ?? 'Removed event';

            if ($timezone === '' && $event !== null) {
                $timezone = $event->timezone;
            }

            if (empty($answer['attending'])) {
                $rows[] = ['label' => $name, 'value' => 'Not attending'];
                continue;
            }

            $value = ['Attending'];
            foreach (['food_option_id' => 'Meal', 'beverage_option_id' => 'Drink'] as $field => $label) {
                if (!empty($answer[$field])) {
                    $value[] = $label . ': ' . (MenuItem::find((int) $answer[$field])?->label ?? 'Unavailable option');
                }
            }
            $rows[] = ['label' => $name, 'value' => implode(' · ', $value)];

            $note = trim((string) ($answer['dietary_notes'] ?? ''));
            if ($note !== '') {
                $notes[$note] = $note;
            }
            $label = Invitee::formatDietaryRestrictions(!empty($answer['is_vegetarian']), !empty($answer['is_gluten_free']));
            if ($label !== '') {
                $restrictions[$label] = $label;
            }
        }

        $arrival = $answers['arrival'] ?? null;
        if (is_array($arrival)) {
            $rows[] = ['label' => 'Arrival', 'value' => (new RsvpArrival(
                id: 0, eventId: 0, invitationGroupId: 0, inviteeId: 0,
                arrivalDate: $arrival['date'] ?? null,
                arrivalTime: $arrival['time'] ?? null,
                isUnknown:   ($arrival['status'] ?? '') === RsvpArrival::STATUS_UNKNOWN,
                timezone:    $timezone,
                updatedAt:   '',
            ))->label()];
        }

        $rows[] = ['label' => 'Dietary restrictions', 'value' => $restrictions !== [] ? implode('; ', $restrictions) : 'None'];
        if ($notes !== []) {
            $rows[] = ['label' => 'Dietary needs', 'value' => implode('; ', $notes)];
        }

        $stay = $answers['stay'] ?? null;
        if (is_array($stay)) {
            $rows[] = ['label' => 'Staying at', 'value' => self::stayLabel($stay)];
        }

        return $rows;
    }

    /**
     * Names of the events the guest would attend.
     *
     * @param array<string,mixed> $answers
     * @return string[]
     */
    public static function attendingEventNames(array $answers): array
    {
        $names = [];

        foreach ($answers['events'] ?? [] as $answer) {
            $event = !empty($answer['attending']) ? Event::find((int) ($answer['event_id'] ?? 0)) : null;
            if ($event !== null) {
                $names[] = $event->name;
            }
        }

        return $names;
    }

    // ── Helpers ──────────────────────────────────────────────────────────────

    /**
     * Stored answers → the body RsvpBundleWriter::plan() reads.
     *
     * @param array<string,mixed> $answers
     * @return array{events: array, arrivals: array, stays: array, notes: null}
     */
    private static function toBundleInput(RsvpBundle $solo, array $answers, int $inviteeId): array
    {
        $events = [];

        foreach ($answers['events'] ?? [] as $answer) {
            $eventId = (int) ($answer['event_id'] ?? 0);

            if ($solo->entry($eventId) === null) {
                continue;
            }

            $member  = array_intersect_key($answer, array_flip(self::EVENT_FIELDS));
            $lodging = array_intersect_key($member, array_flip(['lodging_id', 'lodging_is_other', 'lodging_undisclosed']));

            $events[] = [
                'event_id' => $eventId,
                'members'  => [[
                    'invitee_id'  => $inviteeId,
                    'rsvp_status' => !empty($answer['attending']) ? InvitationGroup::RSVP_ATTENDING : InvitationGroup::RSVP_DECLINED,
                ] + array_diff_key($member, $lodging)],
            ] + $lodging;
        }

        $arrival = $answers['arrival'] ?? null;
        $stay    = $solo->stayEntry() !== null ? ($answers['stay'] ?? null) : null;

        return [
            'events'   => $events,
            'arrivals' => is_array($arrival) ? [['invitee_id' => $inviteeId] + $arrival] : [],
            'stays'    => is_array($stay) ? [['invitee_id' => $inviteeId, 'choice' => $stay['choice'] ?? '', 'details' => $stay['details'] ?? '']] : [],
            'notes'    => null,
        ];
    }

    /** @param array<string,mixed> $stay */
    private static function stayLabel(array $stay): string
    {
        $choice  = (string) ($stay['choice'] ?? '');
        $details = trim((string) ($stay['details'] ?? ''));

        if ($choice === RsvpStay::CHOICE_UNDISCLOSED) {
            return 'Prefer not to disclose';
        }

        if ($choice === RsvpStay::CHOICE_OTHER) {
            return $details !== '' ? 'Other: ' . $details : 'Other';
        }

        $lodgingId = (int) substr($choice, strlen('lodging:'));
        foreach (EventLodging::forEvent((int) ($stay['event_id'] ?? 0)) as $lodging) {
            if ($lodging->id === $lodgingId) {
                return $lodging->name;
            }
        }

        return 'Unavailable lodging option';
    }

    /** @param array<string,string> $errors */
    private static function hasErrorFor(array $errors, string $prefix): bool
    {
        foreach (array_keys($errors) as $key) {
            if ($key === $prefix || str_starts_with((string) $key, $prefix . '.')) {
                return true;
            }
        }

        return isset($errors['events']);
    }
}
