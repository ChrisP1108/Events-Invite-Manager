<?php

declare(strict_types=1);

namespace EventsInviteManager\Tests;

use EventsInviteManager\Database\DatabaseManager;
use EventsInviteManager\Models\ConnectionGroup;
use EventsInviteManager\Models\Event;
use EventsInviteManager\Models\EventLodging;
use EventsInviteManager\Models\InvitationGroup;
use EventsInviteManager\Models\Invitee;
use EventsInviteManager\Models\Location;
use EventsInviteManager\Models\MenuItem;
use EventsInviteManager\Models\QrCode;
use EventsInviteManager\Services\ChildEventInvitationSync;

/**
 * Builds isolated event families through the plugin's own models and
 * removes everything it created afterwards. Names carry a "[EIM TEST]" tag.
 */
final class Fixtures
{
    private array $eventIds = [];
    private array $inviteeIds = [];
    private array $locationIds = [];
    private array $menuItemIds = [];
    private array $connectionGroupIds = [];

    /**
     * A parent event with children, open for RSVPs.
     *
     * @param array{children?: int, parentFood?: bool, childFoodIndex?: ?int, lodging?: bool, start?: string, deadline?: string, childDeadline?: ?string} $options
     * @return array{parent: int, children: int[], food: int[], beverage: int[], childFood: int[], lodging: ?int}
     */
    public function family(array $options = []): array
    {
        $children = $options['children'] ?? 2;
        $start    = $options['start'] ?? gmdate('Y-m-d H:i:s', time() - DAY_IN_SECONDS);
        $deadline = $options['deadline'] ?? gmdate('Y-m-d H:i:s', time() + 30 * DAY_IN_SECONDS);
        $parentFood = $options['parentFood'] ?? false;

        $parent = $this->event([
            'name'                     => '[EIM TEST] Ceremony',
            'start_datetime'           => '2027-06-12 17:15:00',
            'end_datetime'             => '2027-06-12 18:15:00',
            'timezone'                 => 'America/Denver',
            'rsvp_start_datetime'      => $start,
            'rsvp_deadline'            => $deadline,
            'rsvp_page_id'             => 25,
            'dashboard_page_id'        => 27,
            'rsvp_before_start_page_id'=> 20,
            'lodging_enabled'          => !empty($options['lodging']) ? 1 : 0,
            'food_options_enabled'     => $parentFood ? 1 : 0,
            'beverage_options_enabled' => $parentFood ? 1 : 0,
        ]);

        $result = ['parent' => $parent, 'children' => [], 'food' => [], 'beverage' => [], 'childFood' => [], 'lodging' => null];

        if ($parentFood) {
            $result['food'][]     = $this->menuItem($parent, MenuItem::TYPE_FOOD, 'Test Salmon');
            $result['food'][]     = $this->menuItem($parent, MenuItem::TYPE_FOOD, 'Test Risotto');
            $result['beverage'][] = $this->menuItem($parent, MenuItem::TYPE_BEVERAGE, 'Test Champagne');
        }

        if (!empty($options['lodging'])) {
            $location = Location::create(['name' => '[EIM TEST] Hotel', 'has_lodging' => 1, 'city' => 'Park City', 'state' => 'UT']);
            $this->locationIds[] = $location;
            EventLodging::create($parent, (int) $location, 1);
            $result['lodging'] = EventLodging::forEvent($parent)[0]->id;
        }

        for ($i = 0; $i < $children; $i++) {
            $hasFood = ($options['childFoodIndex'] ?? null) === $i;
            $child   = $this->event([
                'name'                 => '[EIM TEST] Child ' . ($i + 1),
                'start_datetime'       => '2027-06-1' . (2 + $i) . ' 01:00:00',
                'end_datetime'         => '2027-06-1' . (2 + $i) . ' 04:00:00',
                'timezone'             => 'America/Denver',
                'rsvp_start_datetime'  => $start,
                'rsvp_deadline'        => ($i === 0 && isset($options['childDeadline'])) ? $options['childDeadline'] : $deadline,
                'rsvp_page_id'         => 25,
                'dashboard_page_id'    => 27,
                'food_options_enabled' => $hasFood ? 1 : 0,
            ]);

            if ($hasFood) {
                $result['childFood'][] = $this->menuItem($child, MenuItem::TYPE_FOOD, 'Test Tacos');
                $result['childFood'][] = $this->menuItem($child, MenuItem::TYPE_FOOD, 'Test Enchiladas');
            }

            $linked = ChildEventInvitationSync::linkChildEvent($child, $parent);
            if (!$linked['success']) {
                throw new \RuntimeException('Could not link child: ' . ($linked['error'] ?? '?'));
            }
            $result['children'][] = $child;
        }

        return $result;
    }

    /**
     * Adds an invitation (and its QR code) to a parent event; children inherit it.
     *
     * @param string[] $firstNames
     * @return array{code: string, group: int, members: int[], connection_group: ?int}
     */
    public function invitation(int $parentEventId, array $firstNames, bool $withConnectionGroup = true): array
    {
        $ids = [];
        foreach ($firstNames as $name) {
            $id = Invitee::create(['first_name' => $name, 'last_name' => '[EIM TEST]', 'email' => strtolower($name) . '.' . wp_generate_password(6, false) . '@example.test']);
            $this->inviteeIds[] = $id;
            $ids[] = (int) $id;
        }

        $connectionGroupId = null;
        if ($withConnectionGroup && count($ids) > 1) {
            $cg = ConnectionGroup::create('[EIM TEST] ' . implode(' & ', $firstNames), $ids);
            $connectionGroupId = $cg?->id;
            $this->connectionGroupIds[] = $connectionGroupId;
        }

        $created = ChildEventInvitationSync::createGroupWithSync($parentEventId, $ids[0], array_slice($ids, 1));
        if (!$created['success'] || $created['group'] === null) {
            throw new \RuntimeException('Could not create invitation group');
        }

        $code = strtoupper(wp_generate_password(16, false));
        QrCode::create($parentEventId, $created['group']->id, $code, '');

        return ['code' => $code, 'group' => $created['group']->id, 'members' => $ids, 'connection_group' => $connectionGroupId];
    }

    public function event(array $data): int
    {
        $id = Event::create($data);
        if ($id === false) {
            throw new \RuntimeException('Could not create event');
        }
        $this->eventIds[] = $id;

        return $id;
    }

    public function menuItem(int $eventId, string $type, string $label): int
    {
        $item = MenuItem::create(['type' => $type, 'label' => '[EIM TEST] ' . $label]);
        $this->menuItemIds[] = $item->id;
        MenuItem::addToEvent($eventId, $item->id);

        return $item->id;
    }

    /** Deletes every row the fixtures created, child tables first. */
    public function cleanup(): void
    {
        global $wpdb;

        if (!empty($this->eventIds)) {
            $events = implode(',', array_map('intval', $this->eventIds));
            $groups = $wpdb->get_col('SELECT id FROM ' . DatabaseManager::invitationGroupsTable() . " WHERE event_id IN ({$events})");
            if (!empty($groups)) {
                $groupList = implode(',', array_map('intval', $groups));
                $wpdb->query('DELETE FROM ' . DatabaseManager::invitationGroupMembersTable() . " WHERE group_id IN ({$groupList})");
                $wpdb->query('DELETE FROM ' . DatabaseManager::rsvpArrivalsTable() . " WHERE invitation_group_id IN ({$groupList})");
                $wpdb->query('DELETE FROM ' . DatabaseManager::rsvpStaysTable() . " WHERE invitation_group_id IN ({$groupList})");
            }
            foreach ([
                DatabaseManager::invitationGroupsTable(),
                DatabaseManager::qrCodesTable(),
                DatabaseManager::eventInviteesTable(),
                DatabaseManager::eventMenuItemsTable(),
                DatabaseManager::eventLodgingTable(),
                DatabaseManager::eventMessagesTable(),
                DatabaseManager::rsvpArrivalsTable(),
                DatabaseManager::rsvpStaysTable(),
            ] as $table) {
                $wpdb->query("DELETE FROM {$table} WHERE event_id IN ({$events})");
            }
            $wpdb->query('DELETE FROM ' . DatabaseManager::eventsTable() . " WHERE id IN ({$events})");
        }

        foreach ([
            [DatabaseManager::inviteesTable(), $this->inviteeIds, 'id'],
            [DatabaseManager::inviteeConnectionGroupMembersTable(), $this->connectionGroupIds, 'group_id'],
            [DatabaseManager::inviteeConnectionGroupsTable(), $this->connectionGroupIds, 'id'],
            [DatabaseManager::locationsTable(), $this->locationIds, 'id'],
            [DatabaseManager::menuItemsTable(), $this->menuItemIds, 'id'],
        ] as [$table, $ids, $column]) {
            $ids = array_filter(array_map('intval', $ids));
            if (!empty($ids)) {
                $wpdb->query("DELETE FROM {$table} WHERE {$column} IN (" . implode(',', $ids) . ')');
            }
        }

        $this->eventIds = $this->inviteeIds = $this->locationIds = $this->menuItemIds = $this->connectionGroupIds = [];
    }
}
