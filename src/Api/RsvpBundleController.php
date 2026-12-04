<?php

declare(strict_types=1);

namespace EventsInviteManager\Api;

if (!defined('ABSPATH')) exit;

use EventsInviteManager\Database\DatabaseManager;
use EventsInviteManager\Models\ConnectionGroup;
use EventsInviteManager\Models\EventLodging;
use EventsInviteManager\Models\InvitationGroup;
use EventsInviteManager\Models\Invitee;
use EventsInviteManager\Models\MenuItem;
use EventsInviteManager\Models\RsvpArrival;
use EventsInviteManager\Models\RsvpStay;
use EventsInviteManager\Services\RsvpBundle;
use EventsInviteManager\Services\RsvpBundleResolver;
use EventsInviteManager\Services\RsvpFlowResolver;
use WP_REST_Request;
use WP_REST_Response;

/**
 * The combined RSVP for a whole invitation: the code's own event plus every
 * child event it is authorised for, answered in one request.
 *
 *   GET  /eim/v1/rsvp-bundle?confirmation_code=
 *   POST /eim/v1/rsvp-bundle
 *
 * POST body:
 *
 *   {
 *     "confirmation_code": "…",
 *     "expected_revision": "…",            // from GET; a stale value is refused with 409
 *     "events": [{
 *        "event_id": 4,
 *        "members": [{ "invitee_id": 17, "rsvp_status": "attending"|"declined",
 *                      "food_option_id": 5, "beverage_option_id": 9, "dietary_notes": "…" }],
 *        "lodging_id": 3 | "lodging_is_other": true | "lodging_undisclosed": true,
 *        "lodging_booked": true, "lodging_notes": "…"
 *     }],
 *     "arrivals": [{ "invitee_id": 17, "status": "unanswered"|"unknown"|"date"|"datetime",
 *                    "date": "2027-06-11", "time": "15:30" }],
 *     "stays": [{ "invitee_id": 17, "choice": "lodging:3"|"other"|"undisclosed", "details": "…" }],
 *     "rsvp_notes": "…"                    // the invitation-wide note (root event's group)
 *   }
 *
 * Rules:
 * - Everything is validated before anything is written, and the whole save
 *   runs in one database transaction that re-reads and verifies what it wrote
 *   before committing. Either every change is stored or none is.
 * - Only people on the invitation and events the code is authorised for are
 *   accepted. A member omitted from an event keeps their current answer; a
 *   pending member is never declined implicitly.
 * - The parent's RSVP window applies to every event in the family
 *   (RsvpBundle::accessFor()); each event's answers decide whether it is
 *   closed or only attendance-locked after the deadline.
 * - Everyone attending anything must have an arrival answer (a date, or
 *   "unknown"), a stay when the family offers lodging, and — when newly
 *   attending an event — a dietary answer (`dietary_notes`, empty meaning none).
 * - Attending members must have every required menu choice, and an event
 *   requiring lodging must have a lodging choice for its attending guests.
 *   Not attending clears that event's selections, as POST /register does.
 * - The single-event endpoints keep working unchanged alongside this one.
 */
class RsvpBundleController extends AbstractApiController
{
    private const STATUSES = [InvitationGroup::RSVP_ATTENDING, InvitationGroup::RSVP_DECLINED];

    private RsvpBundleResolver $bundleResolver;

    public function __construct(?RsvpFlowResolver $resolver = null, ?RsvpBundleResolver $bundleResolver = null)
    {
        parent::__construct($resolver);
        $this->bundleResolver = $bundleResolver ?? new RsvpBundleResolver($this->resolver);
    }

    // ── GET ──────────────────────────────────────────────────────────────────

    public function handleGetBundle(WP_REST_Request $request): WP_REST_Response
    {
        $code   = trim((string) $request->get_param('confirmation_code'));
        $bundle = $this->bundleResolver->resolve($code);

        if ($bundle === null) {
            return $this->notFound();
        }

        return new WP_REST_Response(['success' => true] + $this->bundlePayload($bundle), 200);
    }

    // ── POST ─────────────────────────────────────────────────────────────────

    public function handleSaveBundle(WP_REST_Request $request): WP_REST_Response
    {
        global $wpdb;

        $code = trim((string) $request->get_param('confirmation_code'));

        if ($this->bundleResolver->resolve($code) === null) {
            return $this->notFound();
        }

        if (($throttled = $this->throttleGuestWrite($code, 'rsvp_bundle', 30)) !== null) {
            return $throttled;
        }

        $input = [
            'events'   => $request->get_param('events'),
            'arrivals' => $request->get_param('arrivals'),
            'notes'    => $request->get_param('rsvp_notes'),
            'stays'    => $request->get_param('stays'),
        ];
        $expectedRevision = trim((string) ($request->get_param('expected_revision') ?? ''));

        $wpdb->query('START TRANSACTION');

        // Serialise saves for this invitation (both people on a couple's
        // invitation pressing Send at once). Read inside the lock.
        $bundle = $this->bundleResolver->resolve($code);
        if ($bundle === null) {
            $wpdb->query('ROLLBACK');
            return $this->notFound();
        }
        $this->lockGroups($bundle);
        $bundle = $this->bundleResolver->resolve($code) ?? $bundle;

        if ($bundle->rootFlow()->rsvpStartPending) {
            $wpdb->query('ROLLBACK');
            return new WP_REST_Response([
                'success'               => false,
                'message'               => 'RSVPs for this invitation are not open yet.',
                'rsvp_start_pending'    => true,
                'rsvp_start_datetime'   => $bundle->rootEvent->rsvpStartDatetime,
                'rsvp_before_start_url' => $bundle->rootFlow()->rsvpBeforeStartUrl,
                'can_rsvp'              => false,
            ], 422);
        }

        if ($expectedRevision !== '' && !hash_equals($bundle->revision(), $expectedRevision)) {
            $wpdb->query('ROLLBACK');
            return new WP_REST_Response([
                'success'  => false,
                'conflict' => true,
                'message'  => 'Someone else updated this invitation while you were answering. Nothing was saved; please review the latest answers and send again.',
            ] + $this->bundlePayload($bundle), 409);
        }

        $wasComplete = $bundle->isComplete();
        $plan        = $this->plan($bundle, $input);

        if (!empty($plan['errors'])) {
            $wpdb->query('ROLLBACK');
            return $this->validationErrorResponse($plan['errors']);
        }

        if (!$this->apply($bundle, $plan)) {
            $wpdb->query('ROLLBACK');
            return $this->saveFailed();
        }

        $fresh = $this->bundleResolver->resolve($code);

        if ($fresh === null || !$this->verify($fresh, $plan)) {
            $wpdb->query('ROLLBACK');
            return $this->saveFailed();
        }

        if ($wpdb->query('COMMIT') === false) {
            $wpdb->query('ROLLBACK');
            return $this->saveFailed();
        }

        $isComplete = $fresh->isComplete();

        return new WP_REST_Response([
            'success'         => true,
            'saved'           => true,
            'was_complete'    => $wasComplete,
            'newly_completed' => !$wasComplete && $isComplete,
            'message'         => $isComplete ? 'Your RSVP is complete.' : 'Your answers were saved. A few details are still needed.',
        ] + $this->bundlePayload($fresh), 200);
    }

    // ── Planning (validation) ────────────────────────────────────────────────

    /**
     * Validates the request against the locked, current bundle and returns
     * the exact writes to make. Nothing is written here.
     *
     * @param array{events: mixed, arrivals: mixed, notes: mixed} $input
     * @return array{errors: array<string,string>, members: array, lodging: array, arrivals: array, notes: ?string}
     */
    private function plan(RsvpBundle $bundle, array $input): array
    {
        $errors   = [];
        $members  = [];   // [eventId][inviteeId] => ['status' => …, 'extras' => […], 'expect' => […]]
        $lodging  = [];   // [eventId] => ['selection' => extras|null, 'booked' => ?bool, 'notes' => ?string]
        $statuses = [];   // [eventId][inviteeId] => status after the save

        foreach ($bundle->entries as $entry) {
            foreach ($entry['flow']->members as $m) {
                $statuses[$entry['event']->id][$m->id] = $m->rsvpStatus;
            }
        }

        $rawEvents = $input['events'];
        if ($rawEvents !== null && !is_array($rawEvents)) {
            $errors['events'] = 'Events were not understood.';
            $rawEvents = [];
        }

        $seenEvents = [];

        // ── Stays (once per person), parsed first: they also answer the
        //    lodging event's own lodging requirement ──
        $stayEntry      = $bundle->stayEntry();
        $validStayIds   = $stayEntry !== null
            ? array_map(static fn(EventLodging $l): int => $l->id, EventLodging::forEvent($stayEntry['event']->id))
            : [];
        $rootMemberIds  = array_map(static fn(Invitee $m): int => $m->id, $bundle->members());
        $providedStays  = [];
        $rawStays       = $input['stays'] ?? null;

        if ($rawStays !== null && !is_array($rawStays)) {
            $errors['stays'] = 'Where you\'re staying was not understood.';
            $rawStays = [];
        }

        foreach ($rawStays ?? [] as $rawStay) {
            $inviteeId = is_array($rawStay) ? (int) ($rawStay['invitee_id'] ?? 0) : 0;
            $sKey      = 'stays.' . $inviteeId;

            if (!in_array($inviteeId, $rootMemberIds, true)) {
                $errors[$sKey] = 'This guest is not on your invitation.';
                continue;
            }

            if ($stayEntry === null) {
                $errors[$sKey] = 'This invitation doesn\'t ask where guests are staying.';
                continue;
            }

            if (array_key_exists($inviteeId, $providedStays)) {
                $errors[$sKey] = 'This guest\'s stay was sent more than once.';
                continue;
            }

            $result = RsvpStay::normalize($rawStay, $validStayIds);
            foreach ($result['errors'] as $message) {
                $errors[$sKey] = $message;
            }

            if ($result['value'] !== null) {
                $providedStays[$inviteeId] = $result['value'];
            }
        }

        foreach ($rawEvents ?? [] as $rawEvent) {
            $eventId = is_array($rawEvent) ? (int) ($rawEvent['event_id'] ?? 0) : 0;
            $entry   = $eventId > 0 ? $bundle->entry($eventId) : null;
            $key     = 'events.' . $eventId;

            if ($entry === null) {
                $errors[$key] = 'This event is not part of your invitation.';
                continue;
            }

            if (isset($seenEvents[$eventId])) {
                $errors[$key] = 'This event was sent more than once.';
                continue;
            }
            $seenEvents[$eventId] = true;

            $event  = $entry['event'];
            $flow   = $entry['flow'];
            $access = $bundle->accessFor($entry);

            if ($access === RsvpBundle::ACCESS_NOT_OPEN) {
                $errors[$key] = sprintf('RSVPs for %s are not open yet.', $event->name);
                continue;
            }

            if ($access === RsvpBundle::ACCESS_CLOSED) {
                $errors[$key] = sprintf('RSVPs for %s have closed.', $event->name);
                continue;
            }

            $current = [];
            foreach ($flow->members as $m) {
                $current[$m->id] = $m;
            }

            $validFood = $flow->requiresFood ? $this->menuIds($event->id, MenuItem::TYPE_FOOD) : [];
            $validBev  = $flow->requiresBeverage ? $this->menuIds($event->id, MenuItem::TYPE_BEVERAGE) : [];

            $rawMembers = $rawEvent['members'] ?? [];
            if (!is_array($rawMembers)) {
                $errors[$key . '.members'] = 'Guests were not understood.';
                $rawMembers = [];
            }

            foreach ($rawMembers as $rawMember) {
                $inviteeId = is_array($rawMember) ? (int) ($rawMember['invitee_id'] ?? 0) : 0;
                $mKey      = $key . '.members.' . $inviteeId;
                $member    = $current[$inviteeId] ?? null;

                if ($member === null) {
                    $errors[$mKey] = 'This guest is not on your invitation for this event.';
                    continue;
                }

                if (isset($members[$eventId][$inviteeId])) {
                    $errors[$mKey] = 'This guest was sent more than once for this event.';
                    continue;
                }

                $status = $member->rsvpStatus;
                if (array_key_exists('rsvp_status', $rawMember)) {
                    $status = (string) $rawMember['rsvp_status'];
                    if (!in_array($status, self::STATUSES, true)) {
                        $errors[$mKey . '.rsvp_status'] = 'Choose attending or not attending.';
                        continue;
                    }
                }

                if ($access === RsvpBundle::ACCESS_ATTENDANCE_LOCKED && $status !== $member->rsvpStatus) {
                    $errors[$mKey . '.rsvp_status'] = sprintf('The RSVP deadline for %s has passed, so attendance can no longer change.', $event->name);
                    continue;
                }

                if ($status === InvitationGroup::RSVP_PENDING) {
                    // Not answered and not being answered: nothing to write.
                    continue;
                }

                $statuses[$eventId][$inviteeId] = $status;

                if ($status !== InvitationGroup::RSVP_ATTENDING) {
                    $members[$eventId][$inviteeId] = [
                        'status' => $status,
                        'extras' => $this->clearedSelectionExtras(),
                        'expect' => ['food' => null, 'beverage' => null, 'dietary' => ''],
                    ];
                    continue;
                }

                $extras = [];
                $expect = [];
                $name   = $member->firstName !== '' ? $member->firstName : 'this guest';
                $wasAttending = $member->rsvpStatus === InvitationGroup::RSVP_ATTENDING;

                foreach ([
                    'food'     => ['field' => 'food_option_id', 'valid' => $validFood, 'required' => $flow->requiresFood, 'confirmed' => $member->foodConfirmedAt, 'label' => 'meal'],
                    'beverage' => ['field' => 'beverage_option_id', 'valid' => $validBev, 'required' => $flow->requiresBeverage, 'confirmed' => $member->beverageConfirmedAt, 'label' => 'drink'],
                ] as $kind => $rule) {
                    $field = $rule['field'];

                    if (!$rule['required']) {
                        continue;
                    }

                    if (array_key_exists($field, $rawMember) && $rawMember[$field] !== null && $rawMember[$field] !== '') {
                        $id = (int) $rawMember[$field];
                        if ($id <= 0 || !in_array($id, $rule['valid'], true)) {
                            $errors[$mKey . '.' . $field] = sprintf('Choose a valid %s for %s at %s.', $rule['label'], $name, $event->name);
                            continue;
                        }
                        $extras[$field]                        = $id;
                        $extras[$kind . '_confirmed_at']       = current_time('mysql');
                        $expect[$kind]                         = $id;
                    } elseif (!($wasAttending && $rule['confirmed'] !== null)) {
                        $errors[$mKey . '.' . $field] = sprintf('Choose a %s for %s at %s.', $rule['label'], $name, $event->name);
                    }
                }

                if (!$wasAttending && !array_key_exists('dietary_notes', $rawMember)) {
                    $errors[$mKey . '.dietary_notes'] = sprintf('Add any dietary needs for %s, or say there are none.', $name);
                }

                if (array_key_exists('dietary_notes', $rawMember)) {
                    $notes = sanitize_textarea_field((string) $rawMember['dietary_notes']);
                    if (mb_strlen($notes) > self::DIETARY_NOTES_MAX) {
                        $errors[$mKey . '.dietary_notes'] = sprintf('Dietary notes can be at most %d characters.', self::DIETARY_NOTES_MAX);
                    } else {
                        $extras['dietary_notes'] = $notes;
                        $expect['dietary']       = $notes;
                    }
                }

                $members[$eventId][$inviteeId] = ['status' => $status, 'extras' => $extras, 'expect' => $expect];
            }

            // ── Lodging (one shared choice per event) ──
            $lodgingPlan = ['selection' => null, 'booked' => null, 'notes' => null];

            if ($flow->requiresLodging) {
                $validLodging = array_map(static fn(EventLodging $l): int => $l->id, EventLodging::forEvent($event->id));
                $selection    = $this->parseLodgingSelection(array_intersect_key(
                    $rawEvent,
                    array_flip(['lodging_id', 'lodging_is_other', 'lodging_undisclosed'])
                ), $validLodging);

                foreach ($selection['errors'] as $message) {
                    $errors[$key . '.lodging'] = $message;
                }

                if ($selection['provided'] && empty($selection['errors'])) {
                    $lodgingPlan['selection'] = $selection['extras'];
                }

                $attendingAfter = array_keys(array_filter(
                    $statuses[$eventId],
                    static fn(string $s): bool => $s === InvitationGroup::RSVP_ATTENDING
                ));
                $needsChoice = false;
                $isStayEvent = $stayEntry !== null && $stayEntry['event']->id === $event->id;
                foreach ($attendingAfter as $id) {
                    if ($isStayEvent && (isset($providedStays[$id]) || isset($bundle->stays[$id]))) {
                        continue; // answered by the person's own stay
                    }
                    if (!isset($current[$id]) || $current[$id]->rsvpStatus !== InvitationGroup::RSVP_ATTENDING || $current[$id]->lodgingConfirmedAt === null) {
                        $needsChoice = true;
                    }
                }

                if ($needsChoice && $lodgingPlan['selection'] === null && !isset($errors[$key . '.lodging'])) {
                    $errors[$key . '.lodging'] = sprintf('Choose where you\'ll stay for %s, or "Prefer not to disclose".', $event->name);
                }

                if (array_key_exists('lodging_booked', $rawEvent) && $rawEvent['lodging_booked'] !== null && $rawEvent['lodging_booked'] !== '') {
                    $lodgingPlan['booked'] = $this->toBool($rawEvent['lodging_booked']);
                }

                if (array_key_exists('lodging_notes', $rawEvent) && $rawEvent['lodging_notes'] !== null) {
                    $notes = sanitize_textarea_field((string) $rawEvent['lodging_notes']);
                    if (mb_strlen($notes) > self::LODGING_NOTES_MAX) {
                        $errors[$key . '.lodging_notes'] = sprintf('Lodging details can be at most %d characters.', self::LODGING_NOTES_MAX);
                    } else {
                        $lodgingPlan['notes'] = $notes;
                    }
                }

                if ($attendingAfter === []) {
                    // Applied to no one, exactly as POST /register does.
                    $lodgingPlan['selection'] = null;
                }
            }

            $lodging[$eventId] = $lodgingPlan;
        }

        // ── The invitation-wide note ──
        $notes = null;
        if ($input['notes'] !== null) {
            $notes = sanitize_textarea_field((string) $input['notes']);
            if (mb_strlen($notes) > self::RSVP_NOTES_MAX) {
                $errors['rsvp_notes'] = sprintf('Your note can be at most %d characters.', self::RSVP_NOTES_MAX);
                $notes = null;
            } elseif ($bundle->accessFor($bundle->entries[0]) === RsvpBundle::ACCESS_CLOSED && $notes !== $bundle->rootGroup->rsvpNotes) {
                $errors['rsvp_notes'] = 'RSVPs have closed, so your note can no longer change.';
                $notes = null;
            } elseif ($notes === $bundle->rootGroup->rsvpNotes) {
                $notes = null; // unchanged
            }
        }

        // ── Arrivals (once per person for the whole family) ──
        $attendingAnything = [];
        foreach ($statuses as $byInvitee) {
            foreach ($byInvitee as $id => $status) {
                if ($status === InvitationGroup::RSVP_ATTENDING) {
                    $attendingAnything[$id] = true;
                }
            }
        }

        $window        = $bundle->arrivalWindow();
        $arrivals      = [];
        $rawArrivals   = $input['arrivals'];

        if ($rawArrivals !== null && !is_array($rawArrivals)) {
            $errors['arrivals'] = 'Arrival details were not understood.';
            $rawArrivals = [];
        }

        foreach ($rawArrivals ?? [] as $rawArrival) {
            $inviteeId = is_array($rawArrival) ? (int) ($rawArrival['invitee_id'] ?? 0) : 0;
            $aKey      = 'arrivals.' . $inviteeId;

            if (!in_array($inviteeId, $rootMemberIds, true)) {
                $errors[$aKey] = 'This guest is not on your invitation.';
                continue;
            }

            if (array_key_exists($inviteeId, $arrivals)) {
                $errors[$aKey] = 'This guest\'s arrival was sent more than once.';
                continue;
            }

            $result = RsvpArrival::normalize($rawArrival, $window['min_date'], $window['max_date']);
            foreach ($result['errors'] as $field => $message) {
                $errors[$aKey . '.' . $field] = $message;
            }

            if ($result['value'] !== null) {
                $arrivals[$inviteeId] = $result['value'];
            }
        }

        $names = [];
        foreach ($bundle->members() as $m) {
            $names[$m->id] = $m->firstName !== '' ? $m->firstName : 'this guest';
        }

        $stays = [];
        foreach ($rootMemberIds as $id) {
            // Arrival and stay only mean something for people coming to
            // something: they are cleared for anyone attending nothing.
            if (!isset($attendingAnything[$id])) {
                if (isset($arrivals[$id]) || isset($bundle->arrivals[$id])) {
                    $arrivals[$id] = ['status' => RsvpArrival::STATUS_UNANSWERED, 'date' => null, 'time' => null];
                }
                if (isset($providedStays[$id]) || isset($bundle->stays[$id])) {
                    $stays[$id] = null;
                }
                continue;
            }

            // Required for everyone attending: an arrival answer…
            $arrival = $arrivals[$id] ?? null;
            if ($arrival !== null ? $arrival['status'] === RsvpArrival::STATUS_UNANSWERED : !isset($bundle->arrivals[$id])) {
                $errors['arrivals.' . $id] ??= sprintf('Add when %s will arrive, or choose "Not sure when yet".', $names[$id]);
            }

            // …and, when the invitation offers lodging, where they'll stay.
            if ($stayEntry !== null) {
                if (isset($providedStays[$id])) {
                    $stays[$id] = $providedStays[$id];
                } elseif (!isset($bundle->stays[$id]) && !isset($errors['stays.' . $id])) {
                    $errors['stays.' . $id] = sprintf('Choose where %s will stay, or "Prefer not to disclose".', $names[$id]);
                }
            }
        }

        return ['errors' => $errors, 'members' => $members, 'lodging' => $lodging, 'arrivals' => $arrivals, 'notes' => $notes, 'stays' => $stays];
    }

    // ── Writing ──────────────────────────────────────────────────────────────

    /** Applies a validated plan; false as soon as any write fails. */
    private function apply(RsvpBundle $bundle, array $plan): bool
    {
        foreach ($plan['members'] as $eventId => $byInvitee) {
            $group = $bundle->entry((int) $eventId)['group'];

            foreach ($byInvitee as $inviteeId => $write) {
                if (!InvitationGroup::updateMemberRsvp($group->id, (int) $inviteeId, $write['status'], $write['extras'])) {
                    return false;
                }
            }
        }

        foreach ($plan['lodging'] as $eventId => $lodging) {
            $group = $bundle->entry((int) $eventId)['group'];

            if ($lodging['selection'] !== null) {
                // One shared choice, copied onto every attending member (as /register does).
                $freshGroup = InvitationGroup::find($group->id);
                foreach (($freshGroup?->getMembers() ?? []) as $member) {
                    if ($member->rsvpStatus === InvitationGroup::RSVP_ATTENDING
                        && !InvitationGroup::updateMemberRsvp($group->id, $member->id, $member->rsvpStatus, $lodging['selection'])) {
                        return false;
                    }
                }
            }

            if (($lodging['booked'] !== null || $lodging['notes'] !== null)
                && !InvitationGroup::updateLodgingDetails($group->id, $lodging['booked'], $lodging['notes'])) {
                return false;
            }
        }

        if ($plan['notes'] !== null && !InvitationGroup::updateRsvpNotes($bundle->rootGroup->id, $plan['notes'])) {
            return false;
        }

        $timezone = $bundle->timezone();
        foreach ($plan['arrivals'] as $inviteeId => $value) {
            if (!RsvpArrival::save($bundle->rootEvent->id, $bundle->rootGroup->id, (int) $inviteeId, $value, $timezone)) {
                return false;
            }
        }

        return $this->applyStays($bundle, $plan['stays']);
    }

    /**
     * Saves per-person stays and mirrors them onto the lodging event's member
     * rows (lodging_id / other / undisclosed / confirmed), so EIM's lodging
     * requirement, admin views and exports see each person's own choice. The
     * group's lodging notes summarise any "Other" descriptions.
     *
     * @param array<int, ?array{choice: string, lodging_id: ?int, details: string}> $stays null = clear.
     */
    private function applyStays(RsvpBundle $bundle, array $stays): bool
    {
        $stayEntry = $bundle->stayEntry();

        foreach ($stays as $inviteeId => $value) {
            $ok = $value === null
                ? RsvpStay::delete($bundle->rootGroup->id, (int) $inviteeId)
                : RsvpStay::save($bundle->rootEvent->id, $bundle->rootGroup->id, (int) $inviteeId, (int) $stayEntry['event']->id, $value);

            if (!$ok) {
                return false;
            }
        }

        if ($stayEntry === null) {
            return true;
        }

        $current = RsvpStay::forGroup($bundle->rootGroup->id);
        $group   = InvitationGroup::find($stayEntry['group']->id);
        $others  = [];

        foreach (($group?->getMembers() ?? []) as $member) {
            $stay = $current[$member->id] ?? null;

            if ($member->rsvpStatus !== InvitationGroup::RSVP_ATTENDING || $stay === null) {
                continue;
            }

            if (!InvitationGroup::updateMemberRsvp($stayEntry['group']->id, $member->id, $member->rsvpStatus, $stay->memberLodgingExtras())) {
                return false;
            }

            if ($stay->choice === RsvpStay::CHOICE_OTHER && $stay->details !== '') {
                $others[$member->id] = trim($member->firstName) . ': ' . $stay->details;
            }
        }

        if ($stays !== []) {
            $details = array_unique(array_map(static fn(string $o): string => substr($o, strpos($o, ': ') + 2), $others));
            $summary = count($details) === 1 ? reset($details) : implode('; ', $others);

            return InvitationGroup::updateLodgingDetails($stayEntry['group']->id, null, mb_substr($summary, 0, self::LODGING_NOTES_MAX));
        }

        return true;
    }

    /** Re-reads inside the transaction and checks every planned value is stored. */
    private function verify(RsvpBundle $fresh, array $plan): bool
    {
        foreach ($plan['members'] as $eventId => $byInvitee) {
            $entry = $fresh->entry((int) $eventId);
            if ($entry === null) {
                return false;
            }

            $byId = [];
            foreach ($entry['flow']->members as $m) {
                $byId[$m->id] = $m;
            }

            foreach ($byInvitee as $inviteeId => $write) {
                $m = $byId[(int) $inviteeId] ?? null;
                if ($m === null || $m->rsvpStatus !== $write['status']) {
                    return false;
                }
                if (array_key_exists('food', $write['expect']) && $m->foodOptionId !== $write['expect']['food']) {
                    return false;
                }
                if (array_key_exists('beverage', $write['expect']) && $m->beverageOptionId !== $write['expect']['beverage']) {
                    return false;
                }
                if (array_key_exists('dietary', $write['expect']) && $m->dietaryNotes !== $write['expect']['dietary']) {
                    return false;
                }
            }
        }

        foreach ($plan['lodging'] as $eventId => $lodging) {
            $entry = $fresh->entry((int) $eventId);
            if ($entry === null) {
                return false;
            }
            if ($lodging['booked'] !== null && $entry['group']->lodgingBooked !== $lodging['booked']) {
                return false;
            }
            if ($lodging['notes'] !== null && $entry['group']->lodgingNotes !== $lodging['notes']) {
                return false;
            }
            if ($lodging['selection'] !== null) {
                foreach ($entry['flow']->members as $m) {
                    if ($m->rsvpStatus === InvitationGroup::RSVP_ATTENDING
                        && ($m->lodgingId !== $lodging['selection']['lodging_id']
                            || $m->lodgingIsOther !== (bool) $lodging['selection']['lodging_is_other']
                            || $m->lodgingUndisclosed !== (bool) $lodging['selection']['lodging_undisclosed'])) {
                        return false;
                    }
                }
            }
        }

        if ($plan['notes'] !== null && $fresh->rootGroup->rsvpNotes !== $plan['notes']) {
            return false;
        }

        foreach ($plan['stays'] as $inviteeId => $value) {
            $stored = $fresh->stays[(int) $inviteeId] ?? null;
            if ($value === null ? $stored !== null : ($stored === null || $stored->choice !== $value['choice'] || $stored->lodgingId !== $value['lodging_id'] || $stored->details !== $value['details'])) {
                return false;
            }
        }

        foreach ($plan['arrivals'] as $inviteeId => $value) {
            $stored = RsvpArrival::payload($fresh->arrivals[(int) $inviteeId] ?? null, '');
            if ($stored['status'] !== $value['status'] || $stored['date'] !== $value['date'] || $stored['time'] !== $value['time']) {
                return false;
            }
        }

        return true;
    }

    /** Row-locks the family's invitation groups for the rest of the transaction. */
    private function lockGroups(RsvpBundle $bundle): void
    {
        global $wpdb;

        $ids          = array_map(static fn(array $e): int => $e['group']->id, $bundle->entries);
        $placeholders = implode(',', array_fill(0, count($ids), '%d'));
        $table        = DatabaseManager::invitationGroupsTable();

        $wpdb->get_col($wpdb->prepare("SELECT id FROM {$table} WHERE id IN ({$placeholders}) FOR UPDATE", ...$ids)); // phpcs:ignore
    }

    // ── Payload ──────────────────────────────────────────────────────────────

    /**
     * The guest-facing bundle. Contact details (email, phone, address) are
     * deliberately not included.
     *
     * Top-level `next_action` and `dashboard_url` mirror GET /rsvp so code
     * written against that body keeps working with this one.
     *
     * @return array<string,mixed>
     */
    public function bundlePayload(RsvpBundle $bundle): array
    {
        $root       = $bundle->rootFlow();
        $timezone   = $bundle->timezone();
        $connection = ConnectionGroup::forInvitationGroup($bundle->rootGroup);
        $primary    = null;

        foreach ($bundle->members() as $m) {
            if ($m->id === $bundle->rootGroup->primaryInviteeId) {
                $primary = $m;
            }
        }

        $attending = array_flip($bundle->attendingInviteeIds());
        // Shown in date/time order; each event says whether it is the parent.
        $events    = array_map(fn(array $entry): array => $this->eventPayload($bundle, $entry), $bundle->chronologicalEntries());
        $stayEntry = $bundle->stayEntry();
        $anyWritable = false;
        foreach ($events as $event) {
            $anyWritable = $anyWritable || in_array($event['access'], [RsvpBundle::ACCESS_OPEN, RsvpBundle::ACCESS_ATTENDANCE_LOCKED], true);
        }

        return [
            'next_action'             => $bundle->nextAction(),
            'is_complete'             => $bundle->isComplete(),
            'dashboard_url'           => $bundle->dashboardUrl(),
            'rsvp_url'                => $this->buildRsvpEditUrl($bundle->rootEvent, $bundle->code),
            'revision'                => $bundle->revision(),
            'rsvp_start_pending'      => $root->rsvpStartPending,
            'rsvp_start_datetime'     => $bundle->rootEvent->rsvpStartDatetime,
            'rsvp_before_start_url'   => $root->rsvpBeforeStartUrl,
            'rsvp_deadline'           => $bundle->rootEvent->rsvpDeadline,
            'rsvp_deadline_passed'    => $root->rsvpDeadlinePassed,
            'rsvp_after_deadline_url' => $bundle->rootEvent->rsvpAfterDeadlineUrl($bundle->code),
            'can_rsvp'                => $anyWritable,
            'timezone'                => $timezone,
            'arrival_window'          => $bundle->arrivalWindow(),
            'limits'                  => [
                'dietary_notes' => self::DIETARY_NOTES_MAX,
                'rsvp_notes'    => self::RSVP_NOTES_MAX,
                'lodging_notes' => self::LODGING_NOTES_MAX,
                'stay_details'  => RsvpStay::DETAILS_MAX,
                'message'       => self::MESSAGE_MAX,
            ],
            'invitation' => [
                'event_id'              => $bundle->rootEvent->id,
                'invitation_group_id'   => $bundle->rootGroup->id,
                'name'                  => $connection?->name ?? ($primary ? trim($primary->firstName . ' ' . $primary->lastName) : ''),
                'has_connection_group'  => $connection !== null,
                'rsvp_notes'            => $bundle->rootGroup->rsvpNotes,
                'rsvp_notes_updated_at' => $bundle->rootGroup->rsvpNotesUpdatedAt,
            ],
            'members' => array_map(static fn(Invitee $m): array => [
                'invitee_id'   => $m->id,
                'first_name'   => $m->firstName,
                'last_name'    => $m->lastName,
                'full_name'    => trim($m->firstName . ' ' . $m->lastName),
                'is_primary'   => $m->id === $bundle->rootGroup->primaryInviteeId,
                'sort_order'   => $m->sortOrder,
                'is_attending_any' => isset($attending[$m->id]),
                'arrival'      => RsvpArrival::payload($bundle->arrivals[$m->id] ?? null, $timezone),
                'stay'         => isset($bundle->stays[$m->id])
                    ? ['choice' => $bundle->stays[$m->id]->choiceKey(), 'details' => $bundle->stays[$m->id]->details]
                    : null,
            ], $bundle->members()),
            // The per-person "where will you stay" question, or null when no
            // event in the family offers lodging.
            'stay' => $stayEntry !== null ? [
                'event_id' => $stayEntry['event']->id,
                'options'  => array_map(static fn(EventLodging $l): array => [
                    'id'          => $l->id,
                    'name'        => $l->name,
                    'address'     => $l->formattedAddress(),
                    'booking_url' => $l->bookingUrl,
                    'notes'       => $l->notes,
                ], EventLodging::forEvent($stayEntry['event']->id)),
            ] : null,
            'events'             => $events,
            'missing'            => $bundle->missing(),
            'unavailable_events' => array_map(static fn($e): array => ['event_id' => $e->id, 'name' => $e->name], $bundle->unavailable),
        ];
    }

    /**
     * @param array{event: \EventsInviteManager\Models\Event, group: InvitationGroup, flow: \EventsInviteManager\Services\RsvpFlowResult, is_root: bool} $entry
     * @return array<string,mixed>
     */
    private function eventPayload(RsvpBundle $bundle, array $entry): array
    {
        $event  = $entry['event'];
        $group  = $entry['group'];
        $flow   = $entry['flow'];
        $access = $bundle->accessFor($entry);
        // Every event follows the parent's RSVP window in the combined RSVP.
        $window = $bundle->rootFlow();

        $food     = $flow->requiresFood ? MenuItem::forEventByType($event->id, MenuItem::TYPE_FOOD) : [];
        $beverage = $flow->requiresBeverage ? MenuItem::forEventByType($event->id, MenuItem::TYPE_BEVERAGE) : [];
        $lodging  = $flow->requiresLodging ? EventLodging::forEvent($event->id) : [];
        $foodById = $this->menuOptionMap($food);
        $bevById  = $this->menuOptionMap($beverage);
        $lodgeById = $this->lodgingOptionMap($lodging);

        $option = fn(MenuItem $item): array => $this->menuItemPayload($item);

        return [
            'event_id'             => $event->id,
            'is_parent'            => $entry['is_root'],
            'name'                 => $event->name,
            'description'          => $event->description,
            'date'                 => $event->formattedDateTimeRange(),
            'start_datetime'       => $event->startDatetime,
            'end_datetime'         => $event->endDatetime,
            'timezone'             => $event->timezone,
            'venue'                => $event->venueId ? $this->venuePayload($event->venueId) : null,
            'next_action'          => $flow->nextAction,
            'is_complete'          => $flow->isComplete(),
            'access'               => $access,
            'rsvp_start_datetime'  => $bundle->rootEvent->rsvpStartDatetime,
            'rsvp_start_pending'   => $window->rsvpStartPending,
            'rsvp_deadline'        => $bundle->rootEvent->rsvpDeadline,
            'rsvp_deadline_passed' => $window->rsvpDeadlinePassed,
            'requires_food'        => $flow->requiresFood,
            'requires_beverage'    => $flow->requiresBeverage,
            'requires_lodging'     => $flow->requiresLodging,
            'options'              => [
                'food'     => array_map($option, $food),
                'beverage' => array_map($option, $beverage),
            ],
            'lodging_options' => array_map(static fn(EventLodging $l): array => [
                'id'          => $l->id,
                'name'        => $l->name,
                'address'     => $l->formattedAddress(),
                'booking_url' => $l->bookingUrl,
                'is_other'    => $l->isOther,
                'notes'       => $l->notes,
            ], $lodging),
            'invitation_group_id' => $group->id,
            'lodging_booked'      => $group->lodgingBooked,
            'lodging_notes'       => $group->lodgingNotes,
            'members' => array_map(fn(Invitee $m): array => [
                'invitee_id'            => $m->id,
                'rsvp_status'           => $m->rsvpStatus ?: InvitationGroup::RSVP_PENDING,
                'food_option_id'        => $m->foodOptionId,
                'beverage_option_id'    => $m->beverageOptionId,
                'food'                  => $m->rsvpStatus === InvitationGroup::RSVP_ATTENDING ? $this->menuSelectionPayload($m->foodOptionId, $foodById) : null,
                'beverage'              => $m->rsvpStatus === InvitationGroup::RSVP_ATTENDING ? $this->menuSelectionPayload($m->beverageOptionId, $bevById) : null,
                'food_confirmed'        => $m->foodConfirmedAt !== null,
                'beverage_confirmed'    => $m->beverageConfirmedAt !== null,
                'dietary_notes'         => $m->dietaryNotes,
                'lodging_id'            => $m->lodgingId,
                'lodging_is_other'      => $m->lodgingIsOther,
                'lodging_undisclosed'   => $m->lodgingUndisclosed,
                'lodging_confirmed'     => $m->lodgingConfirmedAt !== null,
                'lodging'               => $m->rsvpStatus === InvitationGroup::RSVP_ATTENDING ? $this->lodgingSelectionPayload($m, $lodgeById) : null,
            ], $flow->members),
        ];
    }

    // ── Small helpers ────────────────────────────────────────────────────────

    /** @return int[] */
    private function menuIds(int $eventId, string $type): array
    {
        return array_map(static fn(MenuItem $i): int => $i->id, MenuItem::forEventByType($eventId, $type));
    }

    private function notFound(): WP_REST_Response
    {
        return new WP_REST_Response(['success' => false, 'message' => 'Invalid or unrecognised confirmation code.'], 404);
    }

    private function saveFailed(): WP_REST_Response
    {
        return new WP_REST_Response([
            'success' => false,
            'message' => 'We couldn\'t save your RSVP. Nothing was changed; please try again.',
        ], 500);
    }
}
