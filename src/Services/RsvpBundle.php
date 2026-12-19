<?php

declare(strict_types=1);

namespace EventsInviteManager\Services;

if (!defined('ABSPATH')) exit;

use EventsInviteManager\Models\Event;
use EventsInviteManager\Models\InvitationGroup;
use EventsInviteManager\Models\Invitee;
use EventsInviteManager\Models\RsvpArrival;
use EventsInviteManager\Models\RsvpStay;

/**
 * One invitation's whole family of events: the confirmation code's own
 * (root) event plus every direct child event the code is authorised for,
 * each with its own RsvpFlowResult.
 *
 * This is the single definition of "the invitation is complete" shared by
 * the REST API, the QR redirect handler and the theme's routing:
 *
 *   An invitation is complete when every available event in the family is
 *   complete by its own rules (RsvpFlowResult::isComplete(): everyone
 *   answered, and attending guests have every required menu and lodging
 *   selection).
 *
 * The root event alone being complete is not enough. A standalone event
 * (no children) is a family of one, so its completion is unchanged.
 *
 * A child whose inherited invitation group is missing (sync incomplete, see
 * RelatedEventAccessResolver) can't be answered by the guest; it is listed in
 * $unavailable and doesn't block completion, rather than trapping the guest.
 *
 * One invitation, one RSVP window: in the combined RSVP every child event
 * follows the parent's RSVP start and deadline (accessFor()), so a guest can
 * answer the whole invitation as soon as the parent opens. The child's own
 * window still applies to the single-event endpoints.
 *
 * Read-only value object; build it with RsvpBundleResolver.
 */
final class RsvpBundle
{
    public const ACCESS_OPEN              = 'open';
    public const ACCESS_NOT_OPEN          = 'not-open';
    public const ACCESS_CLOSED            = 'closed';
    public const ACCESS_ATTENDANCE_LOCKED = 'attendance-locked';

    /**
     * @param string $code
     * @param Event $rootEvent
     * @param InvitationGroup $rootGroup
     * @param array<int, array{event: Event, group: InvitationGroup, flow: RsvpFlowResult, is_root: bool}> $entries Root first, then children in display order.
     * @param Event[] $unavailable Children the code is authorised for but that have no materialised group.
     * @param array<int, RsvpArrival> $arrivals Keyed by invitee ID (root group scope).
     * @param array<int, RsvpStay>    $stays    Keyed by invitee ID (root group scope).
     */
    public function __construct(
        public readonly string          $code,
        public readonly Event           $rootEvent,
        public readonly InvitationGroup $rootGroup,
        public readonly array           $entries,
        public readonly array           $unavailable,
        public readonly array           $arrivals,
        public readonly array           $stays = [],
    ) {}

    /** The root event's flow. */
    public function rootFlow(): RsvpFlowResult
    {
        return $this->entries[0]['flow'];
    }

    /**
     * @return array{event: Event, group: InvitationGroup, flow: RsvpFlowResult, is_root: bool}|null
     */
    public function entry(int $eventId): ?array
    {
        foreach ($this->entries as $entry) {
            if ($entry['event']->id === $eventId) {
                return $entry;
            }
        }

        return null;
    }

    /** True when every available event in the family is complete. */
    public function isComplete(): bool
    {
        foreach ($this->entries as $entry) {
            if (!$entry['flow']->isComplete()) {
                return false;
            }
        }

        return true;
    }

    /**
     * The family-level next action, using RsvpFlowResult's vocabulary so
     * existing callers can read it: the earliest unfinished step across the
     * family, otherwise dashboard_redirect when anyone attends anything, or
     * declined when everyone declined everything.
     */
    public function nextAction(): string
    {
        $order = [
            RsvpFlowResult::ACTION_RSVP_REQUIRED,
            RsvpFlowResult::ACTION_MENU_REQUIRED,
            RsvpFlowResult::ACTION_LODGING_REQUIRED,
        ];

        foreach ($order as $action) {
            foreach ($this->entries as $entry) {
                if ($entry['flow']->nextAction === $action) {
                    return $action;
                }
            }
        }

        return $this->hasAnyAttending()
            ? RsvpFlowResult::ACTION_DASHBOARD_REDIRECT
            : RsvpFlowResult::ACTION_DECLINED;
    }

    /**
     * The entries in date/time order (earliest start first; undated events
     * last; ties keep the parent first, then the admin's child order). Used
     * for display — `entries` stays parent-first for the rules above.
     *
     * @return array<int, array{event: Event, group: InvitationGroup, flow: RsvpFlowResult, is_root: bool}>
     */
    public function chronologicalEntries(): array
    {
        $entries = $this->entries;
        $order   = array_flip(array_keys($entries));

        uksort($entries, static function (int $a, int $b) use ($entries, $order): int {
            $startA = $entries[$a]['event']->startDatetime;
            $startB = $entries[$b]['event']->startDatetime;

            if ($startA !== $startB) {
                if ($startA === null || $startA === '') {
                    return 1;
                }
                if ($startB === null || $startB === '') {
                    return -1;
                }

                return strcmp($startA, $startB);
            }

            return $order[$a] <=> $order[$b];
        });

        return array_values($entries);
    }

    /** Whether anyone on the invitation is attending any event. */
    public function hasAnyAttending(): bool
    {
        return $this->attendingInviteeIds() !== [];
    }

    /**
     * Invitees attending at least one event in the family.
     *
     * @return int[]
     */
    public function attendingInviteeIds(): array
    {
        $ids = [];

        foreach ($this->entries as $entry) {
            foreach ($entry['flow']->members as $member) {
                if ($member->rsvpStatus === InvitationGroup::RSVP_ATTENDING) {
                    $ids[$member->id] = $member->id;
                }
            }
        }

        return array_values($ids);
    }

    /**
     * The people on the invitation, in the root group's display order.
     *
     * @return Invitee[]
     */
    public function members(): array
    {
        return $this->rootFlow()->members;
    }

    /**
     * Events still needing something, for "resume where you left off".
     *
     * @return array<int, array{event_id: int, next_action: string, pending_invitee_ids: int[]}>
     */
    public function missing(): array
    {
        $missing = [];

        foreach ($this->entries as $entry) {
            if ($entry['flow']->isComplete()) {
                continue;
            }

            $missing[] = [
                'event_id'            => $entry['event']->id,
                'next_action'         => $entry['flow']->nextAction,
                'pending_invitee_ids' => array_values(array_map(
                    static fn(Invitee $m): int => $m->id,
                    array_filter($entry['flow']->members, static fn(Invitee $m): bool => $m->rsvpStatus === InvitationGroup::RSVP_PENDING)
                )),
            ];
        }

        return $missing;
    }

    /**
     * What the guest may change for one event right now — the same rules
     * RsvpController::handleRegister() enforces for a single event:
     *
     * - not-open: before the RSVP start; nothing can be written.
     * - closed: after the deadline while someone is still unanswered; nothing can be written.
     * - attendance-locked: after the deadline with everyone answered; statuses are
     *   fixed but menu, dietary, lodging and notes can still change.
     * - open: everything can change.
     */
    public static function access(RsvpFlowResult $flow): string
    {
        if ($flow->rsvpStartPending) {
            return self::ACCESS_NOT_OPEN;
        }

        if ($flow->rsvpDeadlinePassed) {
            foreach ($flow->members as $member) {
                if ($member->rsvpStatus === InvitationGroup::RSVP_PENDING) {
                    return self::ACCESS_CLOSED;
                }
            }

            return self::ACCESS_ATTENDANCE_LOCKED;
        }

        return self::ACCESS_OPEN;
    }

    /**
     * What the guest may change for one event in the combined RSVP: the
     * access() rules, using the parent's RSVP window for every event and the
     * event's own answers for "is anyone still unanswered".
     *
     * @param array{event: Event, group: InvitationGroup, flow: RsvpFlowResult, is_root: bool} $entry
     */
    public function accessFor(array $entry): string
    {
        $root = $this->rootFlow();

        if ($root->rsvpStartPending) {
            return self::ACCESS_NOT_OPEN;
        }

        if ($root->rsvpDeadlinePassed) {
            foreach ($entry['flow']->members as $member) {
                if ($member->rsvpStatus === InvitationGroup::RSVP_PENDING) {
                    return self::ACCESS_CLOSED;
                }
            }

            return self::ACCESS_ATTENDANCE_LOCKED;
        }

        return self::ACCESS_OPEN;
    }

    /**
     * The event whose lodging options the per-person stay question uses: the
     * parent when it offers lodging, otherwise the first child that does.
     *
     * @return array{event: Event, group: InvitationGroup, flow: RsvpFlowResult, is_root: bool}|null
     */
    public function stayEntry(): ?array
    {
        foreach ($this->entries as $entry) {
            if ($entry['flow']->requiresLodging) {
                return $entry;
            }
        }

        return null;
    }

    /** The family's time zone (the root event's, else the site's). */
    public function timezone(): string
    {
        foreach ($this->entries as $entry) {
            if ($entry['event']->timezone !== '') {
                return $entry['event']->timezone;
            }
        }

        return wp_timezone_string();
    }

    /**
     * Allowed arrival dates (local to the family's time zone): from
     * RsvpArrival::EARLIEST_DAYS_BEFORE days before the first event starts to
     * RsvpArrival::LATEST_DAYS_AFTER days after the last event starts or ends.
     * Without dated events, a wide sanity range.
     *
     * @return array{min_date: string, max_date: string, timezone: string}
     */
    public function arrivalWindow(): array
    {
        $timezone = $this->timezone();

        try {
            $zone = new \DateTimeZone($timezone);
        } catch (\Throwable) {
            $zone = new \DateTimeZone('UTC');
        }

        $first = null;
        $last  = null;

        foreach ($this->entries as $entry) {
            foreach ([$entry['event']->startDatetime, $entry['event']->endDatetime] as $utc) {
                if ($utc === null || $utc === '') {
                    continue;
                }

                $local = (new \DateTimeImmutable($utc, new \DateTimeZone('UTC')))->setTimezone($zone)->format('Y-m-d');
                $first = $first === null || $local < $first ? $local : $first;
                $last  = $last === null || $local > $last ? $local : $last;
            }
        }

        if ($first === null || $last === null) {
            return ['min_date' => '2000-01-01', 'max_date' => '2099-12-31', 'timezone' => $timezone];
        }

        $min = (new \DateTimeImmutable($first, $zone))->modify('-' . RsvpArrival::EARLIEST_DAYS_BEFORE . ' days')->format('Y-m-d');
        $max = (new \DateTimeImmutable($last, $zone))->modify('+' . RsvpArrival::LATEST_DAYS_AFTER . ' days')->format('Y-m-d');

        return ['min_date' => $min, 'max_date' => $max, 'timezone' => $timezone];
    }

    /**
     * A fingerprint of every answer the guest can change, used as an
     * optimistic-concurrency token: a save sent with an out-of-date revision
     * (someone else on the invitation saved in between) is refused instead of
     * silently overwriting their answers. Timestamps are left out so a no-op
     * save doesn't change it.
     */
    public function revision(): string
    {
        $state = [
            'notes'    => $this->rootGroup->rsvpNotes,
            'events'   => [],
            'arrivals' => [],
        ];

        foreach ($this->entries as $entry) {
            $group  = $entry['group'];
            $event  = [
                'id'      => $entry['event']->id,
                'booked'  => $group->lodgingBooked,
                'lnotes'  => $group->lodgingNotes,
                'members' => [],
            ];

            foreach ($entry['flow']->members as $m) {
                $event['members'][] = [
                    $m->id,
                    $m->rsvpStatus,
                    $m->foodOptionId,
                    $m->beverageOptionId,
                    $m->dietaryNotes,
                    $m->isVegetarian,
                    $m->isGlutenFree,
                    $m->foodConfirmedAt !== null,
                    $m->beverageConfirmedAt !== null,
                    $m->lodgingId,
                    $m->lodgingIsOther,
                    $m->lodgingUndisclosed,
                    $m->lodgingConfirmedAt !== null,
                ];
            }

            $state['events'][] = $event;
        }

        $arrivals = $this->arrivals;
        ksort($arrivals);
        foreach ($arrivals as $inviteeId => $arrival) {
            $state['arrivals'][] = [$inviteeId, $arrival->arrivalDate, $arrival->arrivalTime, $arrival->isUnknown];
        }

        $stays = $this->stays;
        ksort($stays);
        foreach ($stays as $inviteeId => $stay) {
            $state['stays'][] = [$inviteeId, $stay->choice, $stay->lodgingId, $stay->details];
        }

        return substr(hash('sha256', (string) wp_json_encode($state)), 0, 32);
    }

    /** Dashboard URL for the family (the root event's). */
    public function dashboardUrl(): ?string
    {
        return $this->rootFlow()->dashboardUrl ?? $this->rootEvent->dashboardUrl($this->code);
    }
}
