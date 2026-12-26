<?php

declare(strict_types=1);

namespace EventsInviteManager\Services;

if (!defined('ABSPATH')) exit;

use EventsInviteManager\Api\AbstractApiController;
use EventsInviteManager\Database\DatabaseManager;
use EventsInviteManager\Models\EventLodging;
use EventsInviteManager\Models\InvitationGroup;
use EventsInviteManager\Models\Invitee;
use EventsInviteManager\Models\MenuItem;
use EventsInviteManager\Models\RsvpArrival;
use EventsInviteManager\Models\RsvpStay;

/**
 * The combined RSVP's rules and writes, in one place: POST /rsvp-bundle uses
 * them for the people on an invitation, and additional guest requests
 * (GuestRequestAnswers) for the one person being asked for.
 *
 * Callers own the transaction: lockGroups(), plan(), apply(), re-resolve the
 * bundle, verify(), then commit. plan() writes nothing.
 */
final class RsvpBundleWriter
{
    private const STATUSES = [InvitationGroup::RSVP_ATTENDING, InvitationGroup::RSVP_DECLINED];

    private const DIETARY_NOTES_MAX = AbstractApiController::DIETARY_NOTES_MAX;
    private const RSVP_NOTES_MAX    = AbstractApiController::RSVP_NOTES_MAX;
    private const LODGING_NOTES_MAX = AbstractApiController::LODGING_NOTES_MAX;

    // ── Planning (validation) ────────────────────────────────────────────────

    /**
     * Validates the request against the locked, current bundle and returns
     * the exact writes to make. Nothing is written here.
     *
     * @param array{events: mixed, arrivals: mixed, notes: mixed} $input
     * @return array{errors: array<string,string>, members: array, lodging: array, arrivals: array, notes: ?string}
     */
    public function plan(RsvpBundle $bundle, array $input): array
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
                        'extras' => self::clearedSelectionExtras(),
                        'expect' => ['food' => null, 'beverage' => null, 'dietary' => '', 'is_vegetarian' => false, 'is_gluten_free' => false],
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

                if (array_key_exists('dietary_notes', $rawMember)) {
                    $notes = GuestText::clean($rawMember['dietary_notes']);
                    if (mb_strlen($notes) > self::DIETARY_NOTES_MAX) {
                        $errors[$mKey . '.dietary_notes'] = sprintf('Dietary notes can be at most %d characters.', self::DIETARY_NOTES_MAX);
                    } else {
                        $extras['dietary_notes'] = $notes;
                        $expect['dietary']       = $notes;
                    }
                }

                foreach (['is_vegetarian', 'is_gluten_free'] as $restriction) {
                    if (array_key_exists($restriction, $rawMember)) {
                        $extras[$restriction] = self::toBool($rawMember[$restriction]);
                        $expect[$restriction] = $extras[$restriction];
                    }
                }

                $members[$eventId][$inviteeId] = ['status' => $status, 'extras' => $extras, 'expect' => $expect];
            }

            // ── Lodging (one shared choice per event) ──
            $lodgingPlan = ['selection' => null, 'booked' => null, 'notes' => null];

            if ($flow->requiresLodging) {
                $validLodging = array_map(static fn(EventLodging $l): int => $l->id, EventLodging::forEvent($event->id));
                $selection    = self::parseLodgingSelection(array_intersect_key(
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
                    $lodgingPlan['booked'] = self::toBool($rawEvent['lodging_booked']);
                }

                if (array_key_exists('lodging_notes', $rawEvent) && $rawEvent['lodging_notes'] !== null) {
                    $notes = GuestText::clean($rawEvent['lodging_notes']);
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
            $notes = GuestText::clean($input['notes']);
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
    public function apply(RsvpBundle $bundle, array $plan): bool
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
        $staying = 0;

        foreach (($group?->getMembers() ?? []) as $member) {
            $stay = $current[$member->id] ?? null;

            if ($member->rsvpStatus !== InvitationGroup::RSVP_ATTENDING || $stay === null) {
                continue;
            }

            if (!InvitationGroup::updateMemberRsvp($stayEntry['group']->id, $member->id, $member->rsvpStatus, $stay->memberLodgingExtras())) {
                return false;
            }

            $staying++;

            if ($stay->choice === RsvpStay::CHOICE_OTHER && $stay->details !== '') {
                $others[$member->id] = trim($member->firstName) . ': ' . $stay->details;
            }
        }

        if ($stays !== []) {
            $details = array_unique(array_map(static fn(string $o): string => substr($o, strpos($o, ': ') + 2), $others));
            // A place without a name reads as everyone's, so only drop the names when it is.
            $summary = count($details) === 1 && count($others) === $staying ? reset($details) : implode('; ', $others);

            return InvitationGroup::updateLodgingDetails($stayEntry['group']->id, null, mb_substr($summary, 0, self::LODGING_NOTES_MAX));
        }

        return true;
    }

    /** Re-reads inside the transaction and checks every planned value is stored. */
    public function verify(RsvpBundle $fresh, array $plan): bool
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
                if (array_key_exists('is_vegetarian', $write['expect']) && $m->isVegetarian !== $write['expect']['is_vegetarian']) {
                    return false;
                }
                if (array_key_exists('is_gluten_free', $write['expect']) && $m->isGlutenFree !== $write['expect']['is_gluten_free']) {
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

    /**
     * Row-locks the family's invitation groups for the rest of the
     * transaction. Call it before any other read in the transaction.
     */
    public function lockGroups(RsvpBundle $bundle): void
    {
        global $wpdb;

        $ids          = array_map(static fn(array $e): int => $e['group']->id, $bundle->entries);
        $placeholders = implode(',', array_fill(0, count($ids), '%d'));
        $table        = DatabaseManager::invitationGroupsTable();

        $wpdb->get_col($wpdb->prepare("SELECT id FROM {$table} WHERE id IN ({$placeholders}) FOR UPDATE", ...$ids)); // phpcs:ignore
    }

    /** @return int[] */
    private function menuIds(int $eventId, string $type): array
    {
        return array_map(static fn(MenuItem $i): int => $i->id, MenuItem::forEventByType($eventId, $type));
    }

    // ── Shared selection helpers (also used by /register) ────────────────────

    public static function toBool(mixed $value): bool
    {
        return filter_var($value, FILTER_VALIDATE_BOOLEAN);
    }

    /**
     * One lodging choice: an option ID, "other" or "prefer not to disclose".
     *
     * @param array<string,mixed> $source
     * @param int[]               $validLodgingIds
     * @return array{provided: bool, extras: array<string,mixed>, errors: array<string,string>}
     */
    public static function parseLodgingSelection(array $source, array $validLodgingIds): array
    {
        $provided = array_key_exists('lodging_id', $source)
            || array_key_exists('lodging_is_other', $source)
            || array_key_exists('lodging_undisclosed', $source);

        if (!$provided) {
            return ['provided' => false, 'extras' => [], 'errors' => []];
        }

        $lodgingIsOther     = self::toBool($source['lodging_is_other'] ?? false);
        $lodgingUndisclosed = self::toBool($source['lodging_undisclosed'] ?? false);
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
     * The member columns reset when someone isn't attending.
     *
     * @return array<string,mixed>
     */
    public static function clearedSelectionExtras(): array
    {
        return [
            'food_option_id'        => null,
            'beverage_option_id'    => null,
            'dietary_notes'         => '',
            'is_vegetarian'         => false,
            'is_gluten_free'        => false,
            'food_confirmed_at'     => null,
            'beverage_confirmed_at' => null,
            'lodging_id'            => null,
            'lodging_is_other'      => false,
            'lodging_undisclosed'   => false,
            'lodging_confirmed_at'  => null,
        ];
    }
}
