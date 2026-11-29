<?php

declare(strict_types=1);

namespace EventsInviteManager\Api;

if (!defined('ABSPATH')) exit;

use EventsInviteManager\Models\ConnectionGroup;
use EventsInviteManager\Models\Event;
use EventsInviteManager\Models\EventLodging;
use EventsInviteManager\Models\Gift;
use EventsInviteManager\Models\InvitationGroup;
use EventsInviteManager\Models\Invitee;
use EventsInviteManager\Models\Location;
use EventsInviteManager\Models\MenuItem;
use EventsInviteManager\Models\Newsletter;
use EventsInviteManager\Models\QrCode;
use EventsInviteManager\Models\RsvpArrival;
use EventsInviteManager\Services\RsvpBundle;
use EventsInviteManager\Services\RsvpBundleResolver;
use EventsInviteManager\Services\RsvpFlowResolver;
use EventsInviteManager\Services\RsvpFlowResult;
use WP_REST_Response;

abstract class AbstractApiController
{
    /** Length limits shared by the API and the theme's guest forms (exposed in GET /rsvp-bundle). */
    public const DIETARY_NOTES_MAX = 500;   // eim_event_invitation_group_members.dietary_notes is VARCHAR(500)
    public const RSVP_NOTES_MAX    = 2000;
    public const LODGING_NOTES_MAX = 500;
    public const MESSAGE_MAX       = 5000;

    protected RsvpFlowResolver $resolver;

    public function __construct(?RsvpFlowResolver $resolver = null)
    {
        $this->resolver = $resolver ?? new RsvpFlowResolver();
    }

    protected function validationErrorResponse(array $errors): WP_REST_Response
    {
        return new WP_REST_Response([
            'success' => false,
            'message' => 'Please correct the highlighted fields.',
            'errors'  => $errors,
        ], 422);
    }

    /**
     * Enforces a simple per-code write throttle via a transient counter.
     *
     * Call only AFTER the confirmation code has been validated, so unknown
     * codes cannot flood the transients table with counter rows.
     *
     * @param string $code          Validated confirmation code.
     * @param string $action        Short slug isolating each endpoint's counter (e.g. 'messages').
     * @param int    $maxWrites     Writes allowed per window.
     * @param int    $windowSeconds Window length in seconds.
     * @return WP_REST_Response|null A 429 response when over the limit; null when the write may proceed.
     */
    protected function throttleGuestWrite(string $code, string $action, int $maxWrites = 10, int $windowSeconds = HOUR_IN_SECONDS): ?WP_REST_Response
    {
        $key   = 'eim_throttle_' . $action . '_' . md5($code);
        $count = (int) get_transient($key);

        if ($count >= $maxWrites) {
            return new WP_REST_Response(
                ['success' => false, 'message' => 'Too many requests. Please try again later.'],
                429
            );
        }

        set_transient($key, $count + 1, $windowSeconds);

        return null;
    }

    protected function toBool(mixed $value): bool
    {
        return filter_var($value, FILTER_VALIDATE_BOOLEAN);
    }

    /**
     * Resolves the most appropriate connection group ID for an invitation group.
     *
     * See ConnectionGroup::forInvitationGroup() for the matching rules.
     */
    protected function resolveConnectionGroupId(InvitationGroup $group): ?int
    {
        return ConnectionGroup::forInvitationGroup($group)?->id;
    }

    /** @return array<string,mixed> */
    protected function inviteeImagePayload(Invitee $invitee): array
    {
        $thumbnailUrl = $invitee->imageUrl('thumbnail');
        $fullUrl      = $invitee->imageUrl('full');
        $imageUrl     = $invitee->imageUrl('medium');
        if ($imageUrl === '') {
            $imageUrl = $fullUrl !== '' ? $fullUrl : $thumbnailUrl;
        }

        return [
            'image_attachment_id' => $invitee->imageAttachmentId,
            'image_alt'           => $invitee->imageAttachmentId > 0 ? ($invitee->imageAltText() ?: $invitee->fullName()) : '',
            'image_thumbnail_url' => $thumbnailUrl,
            'image_url'           => $imageUrl,
            'image_full_url'      => $fullUrl,
        ];
    }

    protected function buildRsvpEditUrl(Event $event, string $code): ?string
    {
        if ($event->rsvpPageId === null || $event->rsvpPageId <= 0) {
            return null;
        }

        $url = get_permalink($event->rsvpPageId);

        if ($url === false || $url === '') {
            return null;
        }

        $url = add_query_arg('eim_confirmation', rawurlencode($code), $url);

        return add_query_arg('eim_edit', '1', $url);
    }

    /** @return array<string,mixed> */
    protected function dashboardEventPayload(Event $event): array
    {
        return [
            'name'           => $event->name,
            'description'    => $event->description,
            'date'           => $event->formattedDateTimeRange(),
            'start_datetime' => $event->startDatetime,
            'end_datetime'   => $event->endDatetime,
            'timezone'       => $event->timezone,
            'rsvp_start_datetime' => $event->rsvpStartDatetime,
            'rsvp_deadline'       => $event->rsvpDeadline,
            'venue'          => $event->venueId ? $this->venuePayload($event->venueId) : null,
        ];
    }

    protected function venuePayload(int $venueId): ?array
    {
        $venue = Location::find($venueId);

        if ($venue === null) {
            return null;
        }

        return [
            'name'    => $venue->name,
            'address' => $venue->formattedAddress(),
        ];
    }

    /** @return array<string,mixed> */
    protected function rsvpSummaryPayload(RsvpFlowResult $result, string $code): array
    {
        if ($result->event === null || $result->group === null) {
            return [];
        }

        $event        = $result->event;
        $foodOptions  = $event->foodOptionsEnabled
            ? MenuItem::forEventByType($event->id, MenuItem::TYPE_FOOD)
            : [];
        $bevOptions   = $event->beverageOptionsEnabled
            ? MenuItem::forEventByType($event->id, MenuItem::TYPE_BEVERAGE)
            : [];
        $lodging      = $event->lodgingEnabled ? EventLodging::forEvent($event->id) : [];
        $foodById     = $this->menuOptionMap($foodOptions);
        $beverageById = $this->menuOptionMap($bevOptions);
        $lodgingById  = $this->lodgingOptionMap($lodging);
        // Arrival is stored once per person on the parent invitation (empty for child groups).
        $arrivals     = RsvpArrival::forGroup($result->group->id);
        $timezone     = $event->timezone;

        $members = array_map(function (Invitee $member) use ($foodById, $beverageById, $lodgingById, $arrivals, $timezone): array {
            $isAttending = $member->rsvpStatus === InvitationGroup::RSVP_ATTENDING;
            $fullName    = trim($member->firstName . ' ' . $member->lastName);

            return [
                'invitee_id'            => $member->id,
                'first_name'            => $member->firstName,
                'last_name'             => $member->lastName,
                'full_name'             => $fullName !== '' ? $fullName : $member->email,
                'email'                 => $member->email,
                'phone'                 => $member->phone,
                'street_address'        => $member->streetAddress,
                'city'                  => $member->city,
                'state'                 => $member->state,
                'zip_code'              => $member->zipCode,
                'rsvp_status'           => $member->rsvpStatus ?: InvitationGroup::RSVP_PENDING,
                'is_attending'          => $isAttending,
                'registered_at'         => $member->registeredAt,
                'food'                  => $isAttending ? $this->menuSelectionPayload($member->foodOptionId, $foodById) : null,
                'food_confirmed_at'     => $member->foodConfirmedAt,
                'beverage'              => $isAttending ? $this->menuSelectionPayload($member->beverageOptionId, $beverageById) : null,
                'beverage_confirmed_at' => $member->beverageConfirmedAt,
                'dietary_notes'         => $isAttending ? $member->dietaryNotes : '',
                'lodging'               => $isAttending ? $this->lodgingSelectionPayload($member, $lodgingById) : null,
                'lodging_confirmed_at'  => $member->lodgingConfirmedAt,
                'arrival'               => RsvpArrival::payload($arrivals[$member->id] ?? null, $timezone),
            ] + $this->inviteeImagePayload($member);
        }, $result->members);

        $acceptedMembers = array_values(array_filter(
            $members,
            static fn(array $member): bool => (bool) $member['is_attending']
        ));
        $groupLodging = null;
        foreach ($acceptedMembers as $member) {
            if ($member['lodging'] !== null) {
                $groupLodging = $member['lodging'];
                break;
            }
        }

        return [
            'event_id'              => $event->id,
            'invitation_group_id'   => $result->group->id,
            'edit_rsvp_url'         => $this->buildRsvpEditUrl($event, $code),
            'rsvp_start_datetime'   => $event->rsvpStartDatetime,
            'rsvp_start_pending'    => $result->rsvpStartPending,
            'rsvp_before_start_url'   => $result->rsvpBeforeStartUrl,
            'rsvp_deadline'           => $event->rsvpDeadline,
            'rsvp_deadline_passed'    => $result->rsvpDeadlinePassed,
            'rsvp_after_deadline_url' => $result->rsvpAfterDeadlineUrl,
            'can_rsvp'                => !$result->rsvpStartPending && !$result->rsvpDeadlinePassed,
            'rsvp_notes'            => $result->group->rsvpNotes,
            'rsvp_notes_updated_at' => $result->group->rsvpNotesUpdatedAt,
            'lodging_booked'        => $result->group->lodgingBooked,
            'lodging_booked_at'     => $result->group->lodgingBookedAt,
            'lodging_notes'         => $result->group->lodgingNotes,
            'requires_lodging'      => $result->requiresLodging,
            'requires_food'         => $result->requiresFood,
            'requires_beverage'     => $result->requiresBeverage,
            'accepted_count'        => count($acceptedMembers),
            'accepted_members'      => $acceptedMembers,
            'group_lodging'         => $groupLodging,
            'members'               => $members,
        ];
    }

    /**
     * @param MenuItem[] $items
     * @return array<int,array<string,mixed>>
     */
    protected function menuOptionMap(array $items): array
    {
        $map = [];

        foreach ($items as $item) {
            $map[$item->id] = $this->menuItemPayload($item);
        }

        return $map;
    }

    /** @return array<string,mixed> */
    protected function menuItemPayload(MenuItem $item): array
    {
        return [
            'id'          => $item->id,
            'type'        => $item->type,
            'label'       => $item->label,
            'description' => $item->description,
            'sort_order'  => $item->sortOrder,
        ];
    }

    /**
     * Returns the selected menu option, falling back to the global item if the
     * event assignment was later removed.
     *
     * @param array<int,array<string,mixed>> $optionsById
     */
    protected function menuSelectionPayload(?int $id, array $optionsById): ?array
    {
        if ($id === null || $id <= 0) {
            return null;
        }

        if (isset($optionsById[$id])) {
            return $optionsById[$id];
        }

        $item = MenuItem::find($id);

        if ($item === null) {
            return [
                'id'          => $id,
                'type'        => null,
                'label'       => 'Unavailable option',
                'description' => '',
                'sort_order'  => 0,
            ];
        }

        $payload                 = $this->menuItemPayload($item);
        $payload['is_available'] = false;

        return $payload;
    }

    /**
     * @param EventLodging[] $lodging
     * @return array<int,array<string,mixed>>
     */
    protected function lodgingOptionMap(array $lodging): array
    {
        $map = [];

        foreach ($lodging as $option) {
            $map[$option->id] = $this->lodgingOptionPayload($option);
        }

        return $map;
    }

    /** @return array<string,mixed> */
    protected function lodgingOptionPayload(EventLodging $option): array
    {
        return [
            'type'        => 'lodging',
            'id'          => $option->id,
            'name'        => $option->name,
            'address'     => $option->formattedAddress(),
            'booking_url' => $option->bookingUrl,
            'is_other'    => $option->isOther,
        ];
    }

    /**
     * @param array<int,array<string,mixed>> $lodgingById
     */
    protected function lodgingSelectionPayload(Invitee $member, array $lodgingById): ?array
    {
        if ($member->lodgingUndisclosed) {
            return [
                'type'  => 'undisclosed',
                'label' => 'Prefer not to disclose',
            ];
        }

        if ($member->lodgingIsOther) {
            return [
                'type'  => 'other',
                'label' => 'Other',
            ];
        }

        if ($member->lodgingId === null || $member->lodgingId <= 0) {
            return null;
        }

        if (isset($lodgingById[$member->lodgingId])) {
            return $lodgingById[$member->lodgingId];
        }

        return [
            'type'         => 'lodging',
            'id'           => $member->lodgingId,
            'name'         => 'Unavailable lodging option',
            'address'      => '',
            'booking_url'  => '',
            'is_other'     => false,
            'is_available' => false,
        ];
    }

    /** @return array<string,mixed> */
    protected function newsletterSummaryPayload(Newsletter $newsletter, ?Event $event = null): array
    {
        $plainContent = trim(wp_strip_all_tags($newsletter->content));

        $payload = [
            'id'           => $newsletter->id,
            'title'        => $newsletter->title,
            'excerpt'      => wp_trim_words($plainContent, 40, '...'),
            'publish_date' => $newsletter->publishDate,
        ];

        if ($event !== null) {
            $payload['event_id']   = $event->id;
            $payload['event_name'] = $event->name;
        }

        return $payload;
    }

    /** @return array<string,mixed> */
    protected function newsletterDetailPayload(Newsletter $newsletter): array
    {
        return [
            'id'           => $newsletter->id,
            'title'        => $newsletter->title,
            'content'      => $newsletter->content,
            'publish_date' => $newsletter->publishDate,
        ];
    }

    /**
     * Builds the public registry payload for one event.
     *
     * @param InvitationGroup|null $viewerGroup Used only to flag whether it owns a purchase.
     * @return array<string,mixed>
     */
    protected function registryPayloadForEvent(Event $event, ?InvitationGroup $viewerGroup = null): array
    {
        $gifts       = Gift::forEvent($event->id, '', 'name', 'asc');
        $purchaseMap = Gift::purchaseDetailsForEvent($event->id);
        $items       = array_map(
            fn(Gift $gift): array => $this->giftRegistryItemPayload(
                $gift,
                $event->id,
                $purchaseMap[$gift->id] ?? null,
                $viewerGroup
            ),
            $gifts
        );

        $purchasedCount = count(array_filter(
            $items,
            static fn(array $item): bool => !empty($item['is_purchased'])
        ));

        return [
            'count'           => count($items),
            'purchased_count' => $purchasedCount,
            'available_count' => count($items) - $purchasedCount,
            'gifts'           => $items,
        ];
    }

    /** @return array<string,mixed> */
    protected function emptyRegistryPayload(): array
    {
        return [
            'count'           => 0,
            'purchased_count' => 0,
            'available_count' => 0,
            'gifts'           => [],
        ];
    }

    /**
     * @param array<string,mixed>|null $purchase
     * @return array<string,mixed>
     */
    protected function giftRegistryItemPayload(
        Gift $gift,
        int $eventId,
        ?array $purchase = null,
        ?InvitationGroup $viewerGroup = null
    ): array {
        $isPurchased       = !empty($purchase['is_purchased']);
        $ownerGroupId      = isset($purchase['purchased_by_group_id']) ? (int) $purchase['purchased_by_group_id'] : null;
        $ownedByViewer     = $viewerGroup !== null && $ownerGroupId !== null && $ownerGroupId === $viewerGroup->id;
        $imageThumbnailUrl = $gift->imageUrl('thumbnail');
        $imageFullUrl      = $gift->imageUrl('full');
        $imageUrl          = $gift->imageUrl('medium');
        if ($imageUrl === '') {
            $imageUrl = $imageFullUrl !== '' ? $imageFullUrl : $imageThumbnailUrl;
        }

        return [
            'id'                         => $gift->id,
            'event_id'                   => $eventId,
            'name'                       => $gift->name,
            'description'                => $gift->description,
            'price_cents'                => $gift->priceCents,
            'formatted_price'            => $gift->formattedPrice(),
            'website_url'                => $gift->websiteUrl,
            'image_attachment_id'        => $gift->imageAttachmentId,
            'image_alt'                  => $gift->imageAttachmentId > 0 ? ($gift->imageAltText() ?: $gift->name) : '',
            'image_thumbnail_url'        => $imageThumbnailUrl,
            'image_url'                  => $imageUrl,
            'image_full_url'             => $imageFullUrl,
            'is_purchased'               => $isPurchased,
            'purchased_at'               => $isPurchased ? ($purchase['purchased_at'] ?? null) : null,
            'purchased_by_current_group' => $ownedByViewer,
            'can_mark_purchased'         => !$isPurchased || $ownedByViewer,
            'can_unmark_purchased'       => $ownedByViewer,
        ];
    }

    /**
     * Returns upcoming dashboard entries accessible from a QR code.
     *
     * When $requireAttendingMembers is true (the default, used by newsletters and
     * registry), only events with at least one attending member are included.
     * Pass false from the dashboard to include every invited event — pending,
     * declined, or incomplete — so the frontend can show all invitations.
     *
     * When $requireCompleteFlow is true, only events whose flow allows guest
     * content are included (eventFlowAllowsGuestContent(): complete with someone
     * attending, or — when the eim_guest_content_requires_attendance filter is
     * false — complete even if everyone declined).
     *
     * @return array<int,array{group:InvitationGroup,event:Event,code:string,flow:RsvpFlowResult}>
     */
    protected function registeredDashboardEntries(
        RsvpFlowResult $result,
        string $fallbackCode,
        bool $requireCompleteFlow = false,
        bool $requireAttendingMembers = true
    ): array {
        if ($result->group === null) {
            return [];
        }

        $groups       = InvitationGroup::forPrimaryInvitee($result->group->primaryInviteeId);
        $nowUtc       = current_time('mysql', true);
        $entries      = [];
        $seenGroupIds = [];

        foreach ($groups as $group) {
            if (isset($seenGroupIds[$group->id])) {
                continue;
            }
            $seenGroupIds[$group->id] = true;

            $code = $this->confirmationCodeForGroup($group, $result->group, $fallbackCode);
            if ($code === '') {
                continue;
            }

            $flow = $group->id === $result->group->id
                ? $result
                : $this->resolver->resolve($code);

            if (!$flow->success || $flow->event === null || $flow->group === null) {
                continue;
            }

            if ($requireAttendingMembers && $this->guestContentRequiresAttendance() && !$this->hasAttendingMembers($flow->members)) {
                continue;
            }

            if (!$this->isUpcomingEvent($flow->event, $nowUtc)) {
                continue;
            }

            if ($requireCompleteFlow && !$this->eventFlowAllowsGuestContent($flow)) {
                continue;
            }

            $entries[] = [
                'group' => $flow->group,
                'event' => $flow->event,
                'code'  => $code,
                'flow'  => $flow,
            ];
        }

        return $entries;
    }

    /**
     * @param array<int,array{group:InvitationGroup,event:Event,code:string,flow:RsvpFlowResult}> $entries
     * @return array{group:InvitationGroup,event:Event,code:string,flow:RsvpFlowResult}|null
     */
    protected function dashboardEntryForEvent(array $entries, int $eventId): ?array
    {
        foreach ($entries as $entry) {
            if ($entry['event']->id === $eventId) {
                return $entry;
            }
        }

        return null;
    }

    protected function confirmationCodeForGroup(InvitationGroup $group, InvitationGroup $currentGroup, string $fallbackCode): string
    {
        if ($group->id === $currentGroup->id && $fallbackCode !== '') {
            return $fallbackCode;
        }

        $qrCode = QrCode::findForGroup($group->id);

        return $qrCode?->confirmationCode ?? '';
    }

    /**
     * Event datetimes are stored in UTC, so this compares against UTC WordPress time.
     *
     * A parent event's dashboard/newsletter/registry entry bundles its child
     * events' lightweight summaries alongside it (children never get their own
     * cross-event entry, since they share the parent's QR code). So a parent
     * whose own end time has passed is still treated as upcoming as long as at
     * least one of its children hasn't ended yet — otherwise a later reception
     * would disappear from the dashboard the moment an earlier ceremony ends.
     */
    protected function isUpcomingEvent(Event $event, string $nowUtc): bool
    {
        if ($event->parentEventId === null) {
            foreach (Event::childrenOf($event->id) as $child) {
                $childEnd = $child->endDatetime ?? $child->startDatetime ?? null;
                if ($childEnd === null || $childEnd >= $nowUtc) {
                    return true;
                }
            }
        }

        $endDatetime = $event->endDatetime ?? $event->startDatetime ?? null;

        return $endDatetime === null || $endDatetime >= $nowUtc;
    }

    /** @param Invitee[] $members */
    protected function hasAttendingMembers(array $members): bool
    {
        foreach ($members as $member) {
            if ($member->rsvpStatus === InvitationGroup::RSVP_ATTENDING) {
                return true;
            }
        }

        return false;
    }

    // ── Invitation (event family) completion ─────────────────────────────────

    /**
     * Summary of the whole invitation's completion (RsvpBundle), added to the
     * single-event responses so every caller sees the same rule.
     *
     * @return array<string,mixed>|null Null when the code doesn't resolve.
     */
    protected function bundleSummaryPayload(string $code, ?RsvpBundle $bundle = null): ?array
    {
        $bundle ??= (new RsvpBundleResolver($this->resolver))->resolve($code);

        if ($bundle === null) {
            return null;
        }

        return [
            'is_complete'          => $bundle->isComplete(),
            'next_action'          => $bundle->nextAction(),
            'event_ids'            => array_map(static fn(array $e): int => $e['event']->id, $bundle->entries),
            'incomplete_event_ids' => array_map(static fn(array $m): int => $m['event_id'], $bundle->missing()),
            'dashboard_url'        => $bundle->dashboardUrl(),
            'rsvp_url'             => $this->buildRsvpEditUrl($bundle->rootEvent, $code),
        ];
    }

    /**
     * The completion gate shared by /dashboard, /newsletters and /registry:
     * the whole invitation (parent and every child event) must be complete.
     * Returns the 403 response when it isn't, or null to continue.
     */
    protected function incompleteInvitationResponse(string $code, string $what): ?WP_REST_Response
    {
        $bundle = (new RsvpBundleResolver($this->resolver))->resolve($code);

        if ($bundle !== null && $bundle->isComplete()) {
            return null;
        }

        return new WP_REST_Response([
            'success'     => false,
            'message'     => sprintf('Please complete the RSVP flow before %s.', $what),
            'next_action' => $bundle?->nextAction() ?? RsvpFlowResult::ACTION_INVALID_CODE,
            'bundle'      => $bundle !== null ? $this->bundleSummaryPayload($code, $bundle) : null,
        ], 403);
    }

    /**
     * Whether newsletters and the registry are shown only to invitations with
     * someone attending. The plugin default (true) keeps the original rule; a
     * site can open them to every completed invitation, including ones that
     * declined everything, with:
     *
     *     add_filter('eim_guest_content_requires_attendance', '__return_false');
     *
     * Either way the invitation must be complete, authorised for the event,
     * and only published content is returned.
     */
    protected function guestContentRequiresAttendance(): bool
    {
        return (bool) apply_filters('eim_guest_content_requires_attendance', true);
    }

    /** Whether one event's flow state allows its newsletters and registry to be shown. */
    protected function eventFlowAllowsGuestContent(RsvpFlowResult $flow): bool
    {
        if ($flow->nextAction === RsvpFlowResult::ACTION_DASHBOARD_REDIRECT) {
            return true;
        }

        return !$this->guestContentRequiresAttendance() && $flow->isComplete();
    }

    // ── Shared RSVP selection helpers (used by /register and /rsvp-bundle) ──

    /**
     * @param array<string,mixed> $source
     * @param int[]               $validLodgingIds
     * @return array{provided: bool, extras: array<string,mixed>, errors: array<string,string>}
     */
    protected function parseLodgingSelection(array $source, array $validLodgingIds): array
    {
        $provided = array_key_exists('lodging_id', $source)
            || array_key_exists('lodging_is_other', $source)
            || array_key_exists('lodging_undisclosed', $source);

        if (!$provided) {
            return ['provided' => false, 'extras' => [], 'errors' => []];
        }

        $lodgingIsOther     = $this->toBool($source['lodging_is_other'] ?? false);
        $lodgingUndisclosed = $this->toBool($source['lodging_undisclosed'] ?? false);
        $lodgingId          = array_key_exists('lodging_id', $source) ? (int) $source['lodging_id'] : 0;
        $errors             = [];

        if ($lodgingIsOther && $lodgingUndisclosed) {
            $errors['lodging'] = 'Choose either Other or Prefer not to disclose, not both.';
        }

        if (empty($errors)) {
            if ($lodgingIsOther || $lodgingUndisclosed) {
                return [
                    'provided' => true,
                    'extras'   => [
                        'lodging_id'           => null,
                        'lodging_is_other'     => $lodgingIsOther,
                        'lodging_undisclosed'  => $lodgingUndisclosed,
                        'lodging_confirmed_at' => current_time('mysql'),
                    ],
                    'errors' => [],
                ];
            }

            if ($lodgingId > 0 && in_array($lodgingId, $validLodgingIds, true)) {
                return [
                    'provided' => true,
                    'extras'   => [
                        'lodging_id'           => $lodgingId,
                        'lodging_is_other'     => false,
                        'lodging_undisclosed'  => false,
                        'lodging_confirmed_at' => current_time('mysql'),
                    ],
                    'errors' => [],
                ];
            }

            $errors['lodging'] = $lodgingId > 0
                ? 'Choose a valid lodging option for this event.'
                : 'Choose a lodging option, Other, or Prefer not to disclose.';
        }

        return ['provided' => true, 'extras' => [], 'errors' => $errors];
    }

    /**
     * @param array{provided: bool, extras: array<string,mixed>, errors: array<string,string>} $selection
     */
    protected function lodgingSelectionKey(array $selection): string
    {
        if (!$selection['provided'] || !empty($selection['errors']) || empty($selection['extras'])) {
            return '';
        }

        $extras = $selection['extras'];

        if (!empty($extras['lodging_undisclosed'])) {
            return 'undisclosed';
        }

        if (!empty($extras['lodging_is_other'])) {
            return 'other';
        }

        $lodgingId = isset($extras['lodging_id']) ? (int) $extras['lodging_id'] : 0;

        return $lodgingId > 0 ? 'lodging:' . $lodgingId : '';
    }

    /** @return array<string,mixed> */
    protected function clearedSelectionExtras(): array
    {
        return [
            'food_option_id'        => null,
            'beverage_option_id'    => null,
            'dietary_notes'         => '',
            'food_confirmed_at'     => null,
            'beverage_confirmed_at' => null,
            'lodging_id'            => null,
            'lodging_is_other'      => false,
            'lodging_undisclosed'   => false,
            'lodging_confirmed_at'  => null,
        ];
    }
}
