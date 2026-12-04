<?php

declare(strict_types=1);

namespace EventsInviteManager\Tests;

use EventsInviteManager\Database\DatabaseManager;
use EventsInviteManager\Models\EventMessage;
use EventsInviteManager\Services\RsvpBundleResolver;

/**
 * The combined RSVP (GET/POST /rsvp-bundle), completion, arrivals, dietary
 * notes, menus, windows, concurrency and authorisation.
 */
final class BundleTest extends TestCase
{
    // ── Attendance ───────────────────────────────────────────────────────────

    public function testSinglePersonDeclinesCeremonyButAttendsChild(): void
    {
        $f   = $this->fx->family(['children' => 2]);
        $inv = $this->fx->invitation($f['parent'], ['Solo']);
        $id  = $inv['members'][0];

        $bundle = $this->bundle($inv['code']);
        $this->assertSame(3, count($bundle['events']), 'parent + 2 children');
        // Date/time order: child 1 (Jun 12 01:00 UTC), the ceremony (Jun 12 17:15 UTC), child 2 (Jun 13).
        $this->assertSame([$f['children'][0], $f['parent'], $f['children'][1]], array_column($bundle['events'], 'event_id'), 'earliest first');
        $this->assertSame([false, true, false], array_column($bundle['events'], 'is_parent'));
        $this->assertFalse($bundle['is_complete']);
        $this->assertSame(1, count($bundle['members']));
        $this->assertFalse(isset($bundle['members'][0]['email']), 'no contact details in the bundle');

        $r = $this->save($inv['code'], ['events' => [
            ['event_id' => $f['parent'], 'members' => [['invitee_id' => $id, 'rsvp_status' => 'declined']]],
            ['event_id' => $f['children'][0], 'members' => [['invitee_id' => $id, 'rsvp_status' => 'attending']]],
            ['event_id' => $f['children'][1], 'members' => [['invitee_id' => $id, 'rsvp_status' => 'declined']]],
        ]]);

        $this->assertSame(200, $r['status'], 'save ' . wp_json_encode($r['data']));
        $this->assertTrue($r['data']['is_complete']);
        $this->assertTrue($r['data']['newly_completed']);
        $this->assertFalse($r['data']['was_complete']);
        $this->assertSame('dashboard_redirect', $r['data']['next_action'], 'someone attends something');
        $this->assertSame('declined', self::eventMembers($r['data'], $f['parent'])[$id]['rsvp_status']);
        $this->assertSame('attending', self::eventMembers($r['data'], $f['children'][0])[$id]['rsvp_status']);

        // Re-saving a complete invitation reports it was already complete.
        $again = $this->save($inv['code'], ['events' => [['event_id' => $f['children'][1], 'members' => [['invitee_id' => $id, 'rsvp_status' => 'declined']]]]]);
        $this->assertSame(200, $again['status']);
        $this->assertTrue($again['data']['was_complete']);
        $this->assertFalse($again['data']['newly_completed']);
    }

    public function testGroupHasIndependentAnswersPerPersonAndEvent(): void
    {
        $f   = $this->fx->family(['children' => 2]);
        $inv = $this->fx->invitation($f['parent'], ['Ann', 'Ben', 'Cal']);
        [$a, $b, $c] = $inv['members'];

        $r = $this->save($inv['code'], ['events' => [
            ['event_id' => $f['parent'], 'members' => [['invitee_id' => $a, 'rsvp_status' => 'attending'], ['invitee_id' => $b, 'rsvp_status' => 'declined'], ['invitee_id' => $c, 'rsvp_status' => 'attending']]],
            ['event_id' => $f['children'][0], 'members' => [['invitee_id' => $a, 'rsvp_status' => 'declined'], ['invitee_id' => $b, 'rsvp_status' => 'attending'], ['invitee_id' => $c, 'rsvp_status' => 'attending']]],
            ['event_id' => $f['children'][1], 'members' => [['invitee_id' => $a, 'rsvp_status' => 'declined'], ['invitee_id' => $b, 'rsvp_status' => 'declined'], ['invitee_id' => $c, 'rsvp_status' => 'declined']]],
        ]]);

        $this->assertSame(200, $r['status']);
        $p  = self::eventMembers($r['data'], $f['parent']);
        $c1 = self::eventMembers($r['data'], $f['children'][0]);
        $this->assertSame(['attending', 'declined', 'attending'], [$p[$a]['rsvp_status'], $p[$b]['rsvp_status'], $p[$c]['rsvp_status']]);
        $this->assertSame(['declined', 'attending', 'attending'], [$c1[$a]['rsvp_status'], $c1[$b]['rsvp_status'], $c1[$c]['rsvp_status']]);
        $this->assertTrue($r['data']['is_complete']);
    }

    public function testEveryoneDeclinedIsCompleteAndDeclined(): void
    {
        $f   = $this->fx->family(['children' => 1, 'lodging' => true, 'parentFood' => true]);
        $inv = $this->fx->invitation($f['parent'], ['Dee', 'Eve']);
        $events = [];
        foreach ([$f['parent'], $f['children'][0]] as $eventId) {
            $events[] = ['event_id' => $eventId, 'members' => array_map(static fn(int $id) => ['invitee_id' => $id, 'rsvp_status' => 'declined'], $inv['members'])];
        }

        $r = $this->save($inv['code'], ['events' => $events]);

        $this->assertSame(200, $r['status'], wp_json_encode($r['data']));
        $this->assertTrue($r['data']['is_complete'], 'no menu or lodging is needed when nobody attends');
        $this->assertSame('declined', $r['data']['next_action']);

        // A fully declined invitation still reaches the dashboard.
        $this->assertSame(200, $this->rest('GET', 'dashboard', ['confirmation_code' => $inv['code']])['status']);
    }

    public function testPartialSaveKeepsUnansweredEventsPendingAndCanResume(): void
    {
        $f   = $this->fx->family(['children' => 2]);
        $inv = $this->fx->invitation($f['parent'], ['Fay', 'Gus']);
        [$fay, $gus] = $inv['members'];

        // Only the ceremony is answered, and only for Fay.
        $r = $this->save($inv['code'], ['events' => [
            ['event_id' => $f['parent'], 'members' => [['invitee_id' => $fay, 'rsvp_status' => 'attending']]],
        ]]);

        $this->assertSame(200, $r['status']);
        $this->assertFalse($r['data']['is_complete'], 'children still unanswered');
        $this->assertFalse($r['data']['newly_completed']);
        $this->assertSame('pending', self::eventMembers($r['data'], $f['parent'])[$gus]['rsvp_status'], 'an omitted pending guest is never declined implicitly');
        $this->assertSame('pending', self::eventMembers($r['data'], $f['children'][0])[$fay]['rsvp_status']);
        $this->assertSame('rsvp_required', $r['data']['next_action']);
        $this->assertSame(3, count($r['data']['missing']));

        // The parent alone being complete is not enough for the dashboard or redirects.
        $this->save($inv['code'], ['events' => [['event_id' => $f['parent'], 'members' => [['invitee_id' => $gus, 'rsvp_status' => 'declined']]]]]);
        $this->assertSame('dashboard_redirect', $this->rest('GET', 'rsvp', ['confirmation_code' => $inv['code']])['data']['next_action'], 'parent flow itself is complete');
        $this->assertFalse((new RsvpBundleResolver())->isComplete($inv['code']));
        $dash = $this->rest('GET', 'dashboard', ['confirmation_code' => $inv['code']]);
        $this->assertSame(403, $dash['status']);
        $this->assertSame('rsvp_required', $dash['data']['next_action']);
        $this->assertFalse($this->rest('GET', 'rsvp', ['confirmation_code' => $inv['code']])['data']['bundle']['is_complete']);

        // Reopening shows the saved answers untouched.
        $reopened = $this->bundle($inv['code']);
        $this->assertSame('attending', self::eventMembers($reopened, $f['parent'])[$fay]['rsvp_status']);
        $this->assertSame('declined', self::eventMembers($reopened, $f['parent'])[$gus]['rsvp_status']);
    }

    // ── Arrival ──────────────────────────────────────────────────────────────

    public function testArrivalIsStoredOncePerPersonForTheFamily(): void
    {
        $f   = $this->fx->family(['children' => 2]);
        $inv = $this->fx->invitation($f['parent'], ['Hal', 'Ida']);
        [$hal, $ida] = $inv['members'];
        $all = fn(string $status) => array_map(fn(int $e) => ['event_id' => $e, 'members' => [['invitee_id' => $hal, 'rsvp_status' => $status], ['invitee_id' => $ida, 'rsvp_status' => 'attending']]], [$f['parent'], ...$f['children']]);

        $bundle = $this->bundle($inv['code']);
        $this->assertSame('America/Denver', $bundle['arrival_window']['timezone']);
        // Child 1 starts 2027-06-12 01:00 UTC = June 11, 7 PM in Denver; child 2 ends June 12, 10 PM there.
        $this->assertSame('2027-05-12', $bundle['arrival_window']['min_date'], '30 days before the first local event date');
        $this->assertSame('2027-06-12', $bundle['arrival_window']['max_date'], 'last local event date');

        $r = $this->save($inv['code'], ['events' => $all('attending'), 'arrivals' => [
            ['invitee_id' => $hal, 'status' => 'datetime', 'date' => '2027-06-11', 'time' => '15:30'],
            ['invitee_id' => $ida, 'status' => 'date', 'date' => '2027-06-10', 'time' => '09:00'],
        ]]);
        $this->assertSame(200, $r['status'], wp_json_encode($r['data']));
        $members = array_column($r['data']['members'], null, 'invitee_id');
        $this->assertSame(['datetime', '2027-06-11', '15:30', 'America/Denver'], array_values(array_intersect_key($members[$hal]['arrival'], array_flip(['status', 'date', 'time', 'timezone']))));
        $this->assertSame(['date', '2027-06-10', null], [$members[$ida]['arrival']['status'], $members[$ida]['arrival']['date'], $members[$ida]['arrival']['time']], 'date known, time unknown');

        global $wpdb;
        $rows = (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM ' . DatabaseManager::rsvpArrivalsTable() . ' WHERE invitation_group_id = %d', $inv['group']));
        $this->assertSame(2, $rows, 'one row per person, not per event');

        // Shown on the dashboard summary too.
        $dash = $this->rest('GET', 'dashboard', ['confirmation_code' => $inv['code']]);
        $this->assertSame('2027-06-11', array_column($dash['data']['events'][0]['rsvp']['members'], null, 'invitee_id')[$hal]['arrival']['date']);

        // Unknown, then cleared.
        $this->save($inv['code'], ['arrivals' => [['invitee_id' => $hal, 'status' => 'unknown', 'date' => '2027-06-11']]]);
        $this->assertSame(['unknown', null], [array_column($this->bundle($inv['code'])['members'], null, 'invitee_id')[$hal]['arrival']['status'], array_column($this->bundle($inv['code'])['members'], null, 'invitee_id')[$hal]['arrival']['date']]);
        // Arrival is required for attending guests, so it can be changed but not cleared.
        $cleared = $this->save($inv['code'], ['arrivals' => [['invitee_id' => $hal, 'status' => 'unanswered']]]);
        $this->assertSame(422, $cleared['status']);
        $this->assertArrayHasKey("arrivals.{$hal}", $cleared['data']['errors']);
        $this->assertSame('unknown', array_column($this->bundle($inv['code'])['members'], null, 'invitee_id')[$hal]['arrival']['status']);

        // Validation.
        foreach ([
            [['status' => 'date', 'date' => '2027-02-30'], 'arrival_date'],
            [['status' => 'date', 'date' => '2026-01-01'], 'arrival_date'],
            [['status' => 'datetime', 'date' => '2027-06-11', 'time' => '25:00'], 'arrival_time'],
            [['status' => 'datetime', 'time' => '10:00'], 'arrival_date'],
            [['status' => 'soon'], 'arrival'],
        ] as [$value, $field]) {
            $bad = $this->save($inv['code'], ['arrivals' => [['invitee_id' => $hal] + $value]]);
            $this->assertSame(422, $bad['status'], 'rejects ' . wp_json_encode($value));
            $this->assertArrayHasKey("arrivals.{$hal}.{$field}", $bad['data']['errors']);
        }

        // Declining everything removes the arrival (it no longer applies).
        $this->save($inv['code'], ['arrivals' => [['invitee_id' => $hal, 'status' => 'date', 'date' => '2027-06-12']]]);
        $this->save($inv['code'], ['events' => $all('declined')]);
        $this->assertSame('unanswered', array_column($this->bundle($inv['code'])['members'], null, 'invitee_id')[$hal]['arrival']['status']);
        $this->assertSame('date', array_column($this->bundle($inv['code'])['members'], null, 'invitee_id')[$ida]['arrival']['status'], 'others keep theirs');
    }

    public function testArrivalIsScopedToTheInvitation(): void
    {
        $f1 = $this->fx->family(['children' => 0]);
        $f2 = $this->fx->family(['children' => 0]);
        $a  = $this->fx->invitation($f1['parent'], ['Jo']);
        $b  = $this->fx->invitation($f2['parent'], ['Kit']);

        // Kit isn't on Jo's invitation.
        $r = $this->save($a['code'], ['arrivals' => [['invitee_id' => $b['members'][0], 'status' => 'unknown']]]);
        $this->assertSame(422, $r['status']);
        $this->assertArrayHasKey('arrivals.' . $b['members'][0], $r['data']['errors']);
    }

    // ── Menus and dietary notes ──────────────────────────────────────────────

    public function testDietaryNotesWithoutAnyMenuOptions(): void
    {
        $f   = $this->fx->family(['children' => 1]);
        $inv = $this->fx->invitation($f['parent'], ['Lou']);
        $id  = $inv['members'][0];

        $this->assertFalse(self::event($this->bundle($inv['code']), $f['parent'])['requires_food']);

        $r = $this->save($inv['code'], ['events' => [
            ['event_id' => $f['parent'], 'members' => [['invitee_id' => $id, 'rsvp_status' => 'attending', 'dietary_notes' => "  Peanut allergy  \n"]]],
            ['event_id' => $f['children'][0], 'members' => [['invitee_id' => $id, 'rsvp_status' => 'attending', 'dietary_notes' => 'Peanut allergy']]],
        ]]);
        $this->assertSame(200, $r['status'], wp_json_encode($r['data']));
        $this->assertSame('Peanut allergy', self::eventMembers($r['data'], $f['parent'])[$id]['dietary_notes'], 'stored sanitised');
        $this->assertSame('Peanut allergy', self::eventMembers($r['data'], $f['children'][0])[$id]['dietary_notes']);

        // Event-specific notes stay separate when they differ.
        $this->save($inv['code'], ['events' => [['event_id' => $f['children'][0], 'members' => [['invitee_id' => $id, 'dietary_notes' => 'No cilantro']]]]]);
        $b = $this->bundle($inv['code']);
        $this->assertSame('Peanut allergy', self::eventMembers($b, $f['parent'])[$id]['dietary_notes']);
        $this->assertSame('No cilantro', self::eventMembers($b, $f['children'][0])[$id]['dietary_notes']);

        // Length limit matches the column and the guest form.
        $tooLong = $this->save($inv['code'], ['events' => [['event_id' => $f['parent'], 'members' => [['invitee_id' => $id, 'dietary_notes' => str_repeat('x', 501)]]]]]);
        $this->assertSame(422, $tooLong['status']);
        $this->assertArrayHasKey("events.{$f['parent']}.members.{$id}.dietary_notes", $tooLong['data']['errors']);
        $this->assertSame(500, $b['limits']['dietary_notes']);

        // The legacy single-event endpoint enforces the same limit.
        $legacy = $this->rest('POST', 'register', ['confirmation_code' => $inv['code'], 'members' => [['invitee_id' => $id, 'rsvp_status' => 'attending', 'dietary_notes' => str_repeat('y', 600)]]]);
        $this->assertSame(422, $legacy['status']);
    }

    public function testPerEventFoodChoicesAreRequiredAndValidated(): void
    {
        $f   = $this->fx->family(['children' => 2, 'parentFood' => true, 'childFoodIndex' => 1]);
        $inv = $this->fx->invitation($f['parent'], ['Max', 'Ned']);
        [$max, $ned] = $inv['members'];
        $base = fn(array $parentExtra = [], array $childExtra = []) => [
            ['event_id' => $f['parent'], 'members' => [
                ['invitee_id' => $max, 'rsvp_status' => 'attending'] + $parentExtra,
                ['invitee_id' => $ned, 'rsvp_status' => 'declined'],
            ]],
            ['event_id' => $f['children'][0], 'members' => [['invitee_id' => $max, 'rsvp_status' => 'attending'], ['invitee_id' => $ned, 'rsvp_status' => 'attending']]],
            ['event_id' => $f['children'][1], 'members' => [
                ['invitee_id' => $max, 'rsvp_status' => 'declined'],
                ['invitee_id' => $ned, 'rsvp_status' => 'attending'] + $childExtra,
            ]],
        ];

        $b = $this->bundle($inv['code']);
        $this->assertTrue(self::event($b, $f['parent'])['requires_food']);
        $this->assertFalse(self::event($b, $f['children'][0])['requires_food']);
        $this->assertSame(2, count(self::event($b, $f['children'][1])['options']['food']));

        // Missing choices: nothing is saved.
        $missing = $this->save($inv['code'], ['events' => $base()]);
        $this->assertSame(422, $missing['status']);
        $this->assertArrayHasKey("events.{$f['parent']}.members.{$max}.food_option_id", $missing['data']['errors']);
        $this->assertArrayHasKey("events.{$f['parent']}.members.{$max}.beverage_option_id", $missing['data']['errors']);
        $this->assertArrayHasKey("events.{$f['children'][1]}.members.{$ned}.food_option_id", $missing['data']['errors']);
        $this->assertSame('pending', self::eventMembers($this->bundle($inv['code']), $f['children'][0])[$max]['rsvp_status'], 'transactional: valid events were not saved either');

        // An option from another event isn't valid here.
        $wrong = $this->save($inv['code'], ['events' => $base(
            ['food_option_id' => $f['childFood'][0], 'beverage_option_id' => $f['beverage'][0]],
            ['food_option_id' => $f['childFood'][0]]
        )]);
        $this->assertSame(422, $wrong['status']);
        $this->assertArrayHasKey("events.{$f['parent']}.members.{$max}.food_option_id", $wrong['data']['errors']);

        $ok = $this->save($inv['code'], ['events' => $base(
            ['food_option_id' => $f['food'][1], 'beverage_option_id' => $f['beverage'][0]],
            ['food_option_id' => $f['childFood'][1]]
        )]);
        $this->assertSame(200, $ok['status'], wp_json_encode($ok['data']));
        $this->assertTrue($ok['data']['is_complete']);
        $this->assertSame($f['food'][1], self::eventMembers($ok['data'], $f['parent'])[$max]['food_option_id']);
        $this->assertSame($f['childFood'][1], self::eventMembers($ok['data'], $f['children'][1])[$ned]['food_option_id']);
        $this->assertSame(null, self::eventMembers($ok['data'], $f['parent'])[$ned]['food_option_id'], 'declined guests have no meal');

        // Confirmed choices are kept when an edit doesn't resend them.
        $keep = $this->save($inv['code'], ['events' => [['event_id' => $f['parent'], 'members' => [['invitee_id' => $max, 'rsvp_status' => 'attending', 'dietary_notes' => 'Vegetarian']]]]]);
        $this->assertSame(200, $keep['status']);
        $this->assertSame($f['food'][1], self::eventMembers($keep['data'], $f['parent'])[$max]['food_option_id']);
    }

    public function testLodgingIsRequiredOnlyForAttendedLodgingEvents(): void
    {
        $f   = $this->fx->family(['children' => 1, 'lodging' => true]);
        $inv = $this->fx->invitation($f['parent'], ['Oli']);
        $id  = $inv['members'][0];
        $events = fn(string $parent, array $lodging = []) => [
            ['event_id' => $f['parent'], 'members' => [['invitee_id' => $id, 'rsvp_status' => $parent]]] + $lodging,
            ['event_id' => $f['children'][0], 'members' => [['invitee_id' => $id, 'rsvp_status' => 'attending']]],
        ];

        $need = $this->save($inv['code'], ['events' => $events('attending'), 'arrivals' => [['invitee_id' => $id, 'status' => 'unknown']]], true, true);
        $this->assertSame(422, $need['status']);
        $this->assertArrayHasKey("stays.{$id}", $need['data']['errors'], 'a stay is required for everyone attending');

        // The per-event lodging fields still work for API callers.
        $ok = $this->save($inv['code'], ['events' => $events('attending', ['lodging_id' => $f['lodging'], 'lodging_booked' => true]), 'stays' => [['invitee_id' => $id, 'choice' => 'lodging:' . $f['lodging']]]]);
        $this->assertSame(200, $ok['status'], wp_json_encode($ok['data']));
        $this->assertTrue($ok['data']['is_complete']);
        $this->assertTrue(self::event($ok['data'], $f['parent'])['lodging_booked']);
        $this->assertSame($f['lodging'], self::eventMembers($ok['data'], $f['parent'])[$id]['lodging_id']);

        // Declining the ceremony (the lodging event) but attending the child:
        // still asked where they'll stay, once, for the whole celebration.
        $f2   = $this->fx->family(['children' => 1, 'lodging' => true]);
        $inv2 = $this->fx->invitation($f2['parent'], ['Pam']);
        $pam  = $inv2['members'][0];
        $r    = $this->save($inv2['code'], ['events' => [
            ['event_id' => $f2['parent'], 'members' => [['invitee_id' => $pam, 'rsvp_status' => 'declined']]],
            ['event_id' => $f2['children'][0], 'members' => [['invitee_id' => $pam, 'rsvp_status' => 'attending', 'dietary_notes' => '']]],
        ], 'arrivals' => [['invitee_id' => $pam, 'status' => 'unknown']], 'stays' => [['invitee_id' => $pam, 'choice' => 'other', 'details' => 'Staying with family']]], true, true);
        $this->assertSame(200, $r['status'], wp_json_encode($r['data']));
        $this->assertTrue($r['data']['is_complete']);
        $this->assertSame(['choice' => 'other', 'details' => 'Staying with family'], array_column($r['data']['members'], null, 'invitee_id')[$pam]['stay']);
    }

    // ── Windows, concurrency, authorisation ─────────────────────────────────

    public function testRsvpWindowsAreEnforcedPerEvent(): void
    {
        $past = gmdate('Y-m-d H:i:s', time() - HOUR_IN_SECONDS);

        // Not open yet: the whole save is refused.
        $f   = $this->fx->family(['children' => 1, 'start' => gmdate('Y-m-d H:i:s', time() + DAY_IN_SECONDS)]);
        $inv = $this->fx->invitation($f['parent'], ['Quin']);
        $r   = $this->save($inv['code'], ['events' => [['event_id' => $f['parent'], 'members' => [['invitee_id' => $inv['members'][0], 'rsvp_status' => 'attending']]]]]);
        $this->assertSame(422, $r['status']);
        $this->assertTrue($r['data']['rsvp_start_pending']);
        $this->assertSame('not-open', self::event($this->bundle($inv['code']), $f['parent'])['access']);

        // Children follow the parent's window: a child whose own window differs
        // is still open while the parent is.
        $f2   = $this->fx->family(['children' => 2, 'childDeadline' => $past]);
        $inv2 = $this->fx->invitation($f2['parent'], ['Rae']);
        $id   = $inv2['members'][0];
        global $wpdb;
        $wpdb->update(DatabaseManager::eventsTable(), ['rsvp_start_datetime' => gmdate('Y-m-d H:i:s', time() + DAY_IN_SECONDS)], ['id' => $f2['children'][1]]);
        $b = $this->bundle($inv2['code']);
        $this->assertSame('open', self::event($b, $f2['children'][0])['access'], 'own deadline passed, parent open');
        $this->assertSame('open', self::event($b, $f2['children'][1])['access'], 'own start in the future, parent open');
        $open = $this->save($inv2['code'], ['events' => [
            ['event_id' => $f2['children'][0], 'members' => [['invitee_id' => $id, 'rsvp_status' => 'attending']]],
            ['event_id' => $f2['children'][1], 'members' => [['invitee_id' => $id, 'rsvp_status' => 'declined']]],
        ]]);
        $this->assertSame(200, $open['status'], wp_json_encode($open['data']));
        $this->assertFalse($open['data']['is_complete'], 'the parent is still unanswered');

        // The parent's deadline closes every unanswered event.
        $wpdb->update(DatabaseManager::eventsTable(), ['rsvp_deadline' => $past], ['id' => $f2['parent']]);
        $b = $this->bundle($inv2['code']);
        $this->assertSame('closed', self::event($b, $f2['parent'])['access']);
        $this->assertSame('attendance-locked', self::event($b, $f2['children'][0])['access'], 'answered before the deadline');
        $closed = $this->save($inv2['code'], ['events' => [['event_id' => $f2['parent'], 'members' => [['invitee_id' => $id, 'rsvp_status' => 'attending']]]]]);
        $this->assertSame(422, $closed['status']);
        $this->assertArrayHasKey("events.{$f2['parent']}", $closed['data']['errors']);

        // After the deadline with everyone answered, attendance is locked but notes still change.
        $f3   = $this->fx->family(['children' => 0]);
        $inv3 = $this->fx->invitation($f3['parent'], ['Sam']);
        $this->save($inv3['code'], ['events' => [['event_id' => $f3['parent'], 'members' => [['invitee_id' => $inv3['members'][0], 'rsvp_status' => 'attending']]]]]);
        $wpdb->update(DatabaseManager::eventsTable(), ['rsvp_deadline' => $past], ['id' => $f3['parent']]);
        $locked = $this->save($inv3['code'], ['events' => [['event_id' => $f3['parent'], 'members' => [['invitee_id' => $inv3['members'][0], 'rsvp_status' => 'declined']]]]]);
        $this->assertSame(422, $locked['status']);
        $notes = $this->save($inv3['code'], ['events' => [['event_id' => $f3['parent'], 'members' => [['invitee_id' => $inv3['members'][0], 'rsvp_status' => 'attending', 'dietary_notes' => 'Gluten free']]]], 'rsvp_notes' => 'See you there']);
        $this->assertSame(200, $notes['status'], wp_json_encode($notes['data']));
        $this->assertSame('See you there', $notes['data']['invitation']['rsvp_notes']);
    }

    public function testStaleRevisionIsRefusedWithoutWriting(): void
    {
        $f   = $this->fx->family(['children' => 1]);
        $inv = $this->fx->invitation($f['parent'], ['Tia', 'Uma']);
        [$tia, $uma] = $inv['members'];
        $stale = $this->bundle($inv['code'])['revision'];

        // Someone else saves first.
        $this->save($inv['code'], ['events' => [['event_id' => $f['parent'], 'members' => [['invitee_id' => $uma, 'rsvp_status' => 'attending']]]]]);

        $r = $this->save($inv['code'], ['expected_revision' => $stale, 'events' => [['event_id' => $f['parent'], 'members' => [['invitee_id' => $uma, 'rsvp_status' => 'declined'], ['invitee_id' => $tia, 'rsvp_status' => 'declined']]]]]);
        $this->assertSame(409, $r['status']);
        $this->assertTrue($r['data']['conflict']);
        $this->assertSame('attending', self::eventMembers($this->bundle($inv['code']), $f['parent'])[$uma]['rsvp_status'], 'nothing overwritten');
        $this->assertSame('pending', self::eventMembers($this->bundle($inv['code']), $f['parent'])[$tia]['rsvp_status']);
    }

    public function testCodeCannotTouchAnotherInvitationOrEvent(): void
    {
        $f     = $this->fx->family(['children' => 1]);
        $other = $this->fx->family(['children' => 1]);
        $mine  = $this->fx->invitation($f['parent'], ['Val']);
        $yours = $this->fx->invitation($f['parent'], ['Wes']);

        foreach ([
            [['event_id' => $other['parent'], 'members' => [['invitee_id' => $mine['members'][0], 'rsvp_status' => 'attending']]], "events.{$other['parent']}"],
            [['event_id' => $other['children'][0], 'members' => [['invitee_id' => $mine['members'][0], 'rsvp_status' => 'attending']]], "events.{$other['children'][0]}"],
            [['event_id' => $f['parent'], 'members' => [['invitee_id' => $yours['members'][0], 'rsvp_status' => 'declined']]], "events.{$f['parent']}.members.{$yours['members'][0]}"],
            [['event_id' => $f['parent'], 'members' => [['invitee_id' => $mine['members'][0], 'rsvp_status' => 'pending']]], "events.{$f['parent']}.members.{$mine['members'][0]}.rsvp_status"],
        ] as [$event, $errorKey]) {
            $r = $this->save($mine['code'], ['events' => [$event]]);
            $this->assertSame(422, $r['status'], $errorKey);
            $this->assertArrayHasKey($errorKey, $r['data']['errors']);
        }

        $this->assertSame('pending', self::eventMembers($this->bundle($yours['code']), $f['parent'])[$yours['members'][0]]['rsvp_status']);
        $this->assertSame(404, $this->rest('GET', 'rsvp-bundle', ['confirmation_code' => 'NOTAREALCODE0000'])['status']);
    }

    // ── Required answers and per-person stays ────────────────────────────────

    public function testArrivalDietaryAndStayAreRequiredForAttendingGuests(): void
    {
        $f   = $this->fx->family(['children' => 1, 'lodging' => true]);
        $inv = $this->fx->invitation($f['parent'], ['Una', 'Vic']);
        [$una, $vic] = $inv['members'];
        $events = [
            ['event_id' => $f['parent'], 'members' => [['invitee_id' => $una, 'rsvp_status' => 'attending'], ['invitee_id' => $vic, 'rsvp_status' => 'declined']]],
            ['event_id' => $f['children'][0], 'members' => [['invitee_id' => $una, 'rsvp_status' => 'declined'], ['invitee_id' => $vic, 'rsvp_status' => 'declined']]],
        ];

        $r = $this->save($inv['code'], ['events' => $events], true, true);
        $this->assertSame(422, $r['status']);
        $this->assertArrayHasKey("events.{$f['parent']}.members.{$una}.dietary_notes", $r['data']['errors']);
        $this->assertArrayHasKey("arrivals.{$una}", $r['data']['errors']);
        $this->assertArrayHasKey("stays.{$una}", $r['data']['errors']);
        $this->assertFalse(isset($r['data']['errors']["arrivals.{$vic}"]), 'not asked of guests attending nothing');

        // "unanswered" is not an answer for someone attending.
        $events[0]['members'][0]['dietary_notes'] = '';
        $r = $this->save($inv['code'], ['events' => $events, 'arrivals' => [['invitee_id' => $una, 'status' => 'unanswered']], 'stays' => [['invitee_id' => $una, 'choice' => 'undisclosed']]], true, true);
        $this->assertArrayHasKey("arrivals.{$una}", $r['data']['errors']);

        $r = $this->save($inv['code'], ['events' => $events, 'arrivals' => [['invitee_id' => $una, 'status' => 'date', 'date' => '2027-06-11']], 'stays' => [['invitee_id' => $una, 'choice' => 'undisclosed']]], true, true);
        $this->assertSame(200, $r['status'], wp_json_encode($r['data']));

        // Once answered, later edits don't have to resend them.
        $r = $this->save($inv['code'], ['rsvp_notes' => 'Thanks!'], true, true);
        $this->assertSame(200, $r['status'], wp_json_encode($r['data']));
    }

    public function testEachGuestCanStaySomewhereDifferent(): void
    {
        global $wpdb;

        $f     = $this->fx->family(['children' => 1, 'lodging' => true]);
        $inv   = $this->fx->invitation($f['parent'], ['Wyn', 'Xan', 'Yul']);
        [$wyn, $xan, $yul] = $inv['members'];
        $attendAll = fn(array $ids) => array_map(fn(int $e) => ['event_id' => $e, 'members' => array_map(fn(int $id) => ['invitee_id' => $id, 'rsvp_status' => in_array($id, $ids, true) ? 'attending' : 'declined'], $inv['members'])], [$f['parent'], $f['children'][0]]);

        $this->assertSame($f['parent'], $this->bundle($inv['code'])['stay']['event_id']);

        $r = $this->save($inv['code'], ['events' => $attendAll([$wyn, $xan, $yul]), 'stays' => [
            ['invitee_id' => $wyn, 'choice' => 'lodging:' . $f['lodging']],
            ['invitee_id' => $xan, 'choice' => 'other', 'details' => 'Airbnb on Main St'],
            ['invitee_id' => $yul, 'choice' => 'undisclosed'],
        ]]);
        $this->assertSame(200, $r['status'], wp_json_encode($r['data']));
        $this->assertTrue($r['data']['is_complete']);

        $members = self::eventMembers($r['data'], $f['parent']);
        $this->assertSame($f['lodging'], $members[$wyn]['lodging_id'], 'mirrored onto the lodging event per person');
        $this->assertTrue($members[$xan]['lodging_is_other']);
        $this->assertTrue($members[$yul]['lodging_undisclosed']);
        $this->assertSame('Airbnb on Main St', self::event($r['data'], $f['parent'])['lodging_notes']);

        // Invalid choices are refused.
        $bad = $this->save($inv['code'], ['stays' => [['invitee_id' => $wyn, 'choice' => 'lodging:999999']]]);
        $this->assertSame(422, $bad['status']);
        $this->assertArrayHasKey("stays.{$wyn}", $bad['data']['errors']);

        // Declining everything clears the stay.
        $this->save($inv['code'], ['events' => $attendAll([$wyn, $xan])]);
        $this->assertSame(null, array_column($this->bundle($inv['code'])['members'], null, 'invitee_id')[$yul]['stay']);
        $rows = (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM ' . DatabaseManager::rsvpStaysTable() . ' WHERE invitation_group_id = %d', $inv['group']));
        $this->assertSame(2, $rows);
    }

    // ── Compatibility ────────────────────────────────────────────────────────

    public function testSingleEventEndpointsStillWorkAndAgreeOnCompletion(): void
    {
        $f   = $this->fx->family(['children' => 1]);
        $inv = $this->fx->invitation($f['parent'], ['Xia']);
        $id  = $inv['members'][0];

        $parent = $this->rest('POST', 'register', ['confirmation_code' => $inv['code'], 'members' => [['invitee_id' => $id, 'rsvp_status' => 'attending']]]);
        $this->assertSame(200, $parent['status']);
        $this->assertFalse($parent['data']['bundle']['is_complete']);
        $this->assertSame([$f['children'][0]], $parent['data']['bundle']['incomplete_event_ids']);

        $child = $this->rest('POST', 'register', ['confirmation_code' => $inv['code'], 'event_id' => $f['children'][0], 'members' => [['invitee_id' => $id, 'rsvp_status' => 'declined']]]);
        $this->assertSame(200, $child['status']);
        $this->assertTrue($child['data']['bundle']['is_complete']);
        $this->assertTrue($this->bundle($inv['code'])['is_complete']);
        $this->assertSame(200, $this->rest('GET', 'dashboard', ['confirmation_code' => $inv['code']])['status']);
    }

    public function testGuestContentVisibilityRule(): void
    {
        $f   = $this->fx->family(['children' => 0]);
        $inv = $this->fx->invitation($f['parent'], ['Yan']);
        $this->save($inv['code'], ['events' => [['event_id' => $f['parent'], 'members' => [['invitee_id' => $inv['members'][0], 'rsvp_status' => 'declined']]]]]);

        add_filter('eim_guest_content_requires_attendance', '__return_true', 99);
        $this->assertSame(0, $this->rest('GET', 'registry', ['confirmation_code' => $inv['code']])['data']['count'], 'plugin default: attendance required');
        remove_filter('eim_guest_content_requires_attendance', '__return_true', 99);

        add_filter('eim_guest_content_requires_attendance', '__return_false', 99);
        $this->assertSame(1, $this->rest('GET', 'registry', ['confirmation_code' => $inv['code']])['data']['count'], 'opened to completed, declined invitations');
        remove_filter('eim_guest_content_requires_attendance', '__return_false', 99);
    }
}
