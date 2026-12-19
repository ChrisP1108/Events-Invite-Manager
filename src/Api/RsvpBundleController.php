<?php

declare(strict_types=1);

namespace EventsInviteManager\Api;

if (!defined('ABSPATH')) exit;

use EventsInviteManager\Models\ConnectionGroup;
use EventsInviteManager\Models\EventLodging;
use EventsInviteManager\Models\InvitationGroup;
use EventsInviteManager\Models\Invitee;
use EventsInviteManager\Models\MenuItem;
use EventsInviteManager\Models\RequestedInviteeAddOn;
use EventsInviteManager\Models\RsvpArrival;
use EventsInviteManager\Models\RsvpStay;
use EventsInviteManager\Services\RsvpBundle;
use EventsInviteManager\Services\RsvpBundleResolver;
use EventsInviteManager\Services\RsvpBundleWriter;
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
 *                      "food_option_id": 5, "beverage_option_id": 9, "dietary_notes": "…",
 *                      "is_vegetarian": true, "is_gluten_free": false }],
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
 *   "unknown") and a stay when the family offers lodging.
 * - Dietary answers (`dietary_notes`, `is_vegetarian`, `is_gluten_free`) are
 *   optional: blank means none, and one that isn't sent keeps its stored value.
 * - Attending members must have every required menu choice, and an event
 *   requiring lodging must have a lodging choice for its attending guests.
 *   Not attending clears that event's selections, as POST /register does.
 * - The single-event endpoints keep working unchanged alongside this one.
 *
 * The rules and writes themselves live in RsvpBundleWriter.
 */
class RsvpBundleController extends AbstractApiController
{
    private RsvpBundleResolver $bundleResolver;
    private RsvpBundleWriter $writer;

    public function __construct(?RsvpFlowResolver $resolver = null, ?RsvpBundleResolver $bundleResolver = null)
    {
        parent::__construct($resolver);
        $this->bundleResolver = $bundleResolver ?? new RsvpBundleResolver($this->resolver);
        $this->writer         = new RsvpBundleWriter();
    }

    // ── GET ──────────────────────────────────────────────────────────────────

    public function handleGetBundle(WP_REST_Request $request): WP_REST_Response
    {
        $code   = trim((string) $request->get_param('confirmation_code'));
        $bundle = $this->bundleResolver->resolve($code);

        if ($bundle === null) {
            return $this->unknownCodeResponse();
        }

        return new WP_REST_Response(['success' => true] + $this->bundlePayload($bundle), 200);
    }

    // ── POST ─────────────────────────────────────────────────────────────────

    public function handleSaveBundle(WP_REST_Request $request): WP_REST_Response
    {
        global $wpdb;

        $code = trim((string) $request->get_param('confirmation_code'));

        $bundle = $this->bundleResolver->resolve($code);

        if ($bundle === null) {
            return $this->unknownCodeResponse();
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
        // invitation pressing Send at once). The lock must be the
        // transaction's first statement: InnoDB fixes what plain reads see at
        // the first one, so reading before waiting for the lock would compare
        // the revision with answers from before the other save.
        $this->writer->lockGroups($bundle);
        $bundle = $this->bundleResolver->resolve($code);

        if ($bundle === null) {
            $wpdb->query('ROLLBACK');
            return $this->unknownCodeResponse();
        }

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
        $plan        = $this->writer->plan($bundle, $input);

        if (!empty($plan['errors'])) {
            $wpdb->query('ROLLBACK');
            return $this->validationErrorResponse($plan['errors']);
        }

        if (!$this->writer->apply($bundle, $plan)) {
            $wpdb->query('ROLLBACK');
            return $this->saveFailed();
        }

        $fresh = $this->bundleResolver->resolve($code);

        if ($fresh === null || !$this->writer->verify($fresh, $plan)) {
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
                // Whether an additional guest can be requested (GET /request-guest),
                // and whether the dashboard has anything to show about that.
                'guest_requests_allowed' => $bundle->rootGroup->allowGuestRequests,
                'guest_requests_visible' => $bundle->rootGroup->allowGuestRequests
                    || RequestedInviteeAddOn::listForInvitation($bundle->rootGroup->id) !== [],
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
                'is_vegetarian'         => $m->isVegetarian,
                'is_gluten_free'        => $m->isGlutenFree,
                'lodging_id'            => $m->lodgingId,
                'lodging_is_other'      => $m->lodgingIsOther,
                'lodging_undisclosed'   => $m->lodgingUndisclosed,
                'lodging_confirmed'     => $m->lodgingConfirmedAt !== null,
                'lodging'               => $m->rsvpStatus === InvitationGroup::RSVP_ATTENDING ? $this->lodgingSelectionPayload($m, $lodgeById) : null,
            ], $flow->members),
        ];
    }

    // ── Small helpers ────────────────────────────────────────────────────────

    private function saveFailed(): WP_REST_Response
    {
        return new WP_REST_Response([
            'success' => false,
            'message' => 'We couldn\'t save your RSVP. Nothing was changed; please try again.',
        ], 500);
    }
}
