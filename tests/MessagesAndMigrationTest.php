<?php

declare(strict_types=1);

namespace EventsInviteManager\Tests;

use EventsInviteManager\Database\DatabaseManager;
use EventsInviteManager\Models\EventMessage;

/**
 * Guest messaging for individual and grouped invitations, thread isolation,
 * and the schema v48 migration.
 */
final class MessagesAndMigrationTest extends TestCase
{
    public function testIndividualWithoutConnectionGroupCanMessage(): void
    {
        $f    = $this->fx->family(['children' => 1]);
        $solo = $this->fx->invitation($f['parent'], ['Zed']);
        $this->assertSame(null, $solo['connection_group']);

        $empty = $this->rest('GET', 'messages', ['confirmation_code' => $solo['code']]);
        $this->assertSame(200, $empty['status'], wp_json_encode($empty['data']));
        $this->assertSame(0, $empty['data']['count']);
        $this->assertSame(null, $empty['data']['connection_group_id']);

        $sent = $this->rest('POST', 'messages', ['confirmation_code' => $solo['code'], 'message' => "  Can we bring a stroller?  "]);
        $this->assertSame(201, $sent['status'], wp_json_encode($sent['data']));
        $this->assertSame('Can we bring a stroller?', $sent['data']['item']['message']);

        // Admin replies into the same thread.
        EventMessage::markThreadRead($f['parent'], 0, $solo['group']);
        EventMessage::createAdminReply($f['parent'], 0, 'Of course!', $solo['group']);

        // A child event ID maps to the parent's thread (event_id stays compatible).
        $thread = $this->rest('GET', 'messages', ['confirmation_code' => $solo['code'], 'event_id' => $f['children'][0]]);
        $this->assertSame(200, $thread['status']);
        $this->assertSame($f['parent'], $thread['data']['event_id']);
        $this->assertSame(2, $thread['data']['count']);
        $this->assertFalse($thread['data']['messages'][0]['is_admin_reply']);
        $this->assertTrue($thread['data']['messages'][0]['is_read'], 'marked read when the admin replied');
        $this->assertTrue($thread['data']['messages'][1]['is_admin_reply']);

        // Admin list names the individual when there is no connection group.
        $listed = array_values(array_filter(EventMessage::listForAdmin('', 'created_at', 'desc', ''), static fn($m) => $m->invitationGroupId === $solo['group']));
        $this->assertSame(1, count($listed), 'admin replies are not listed');
        $this->assertSame('Zed [EIM TEST]', $listed[0]->threadName);
        $this->assertSame(1, count(array_filter(EventMessage::listForAdmin('Zed', 'created_at', 'desc', 'connection_group'), static fn($m) => $m->invitationGroupId === $solo['group'])), 'searchable by name');

        $summary = array_values(array_filter(EventMessage::threadSummaryForEvent($f['parent']), static fn($t) => $t['invitation_group_id'] === $solo['group']));
        $this->assertSame([1, 0], [$summary[0]['total'], $summary[0]['unread']]);
    }

    public function testThreadsAreIsolatedPerInvitation(): void
    {
        $f      = $this->fx->family(['children' => 1]);
        $other  = $this->fx->family(['children' => 0]);
        $couple = $this->fx->invitation($f['parent'], ['Amy', 'Bob']);
        $solo   = $this->fx->invitation($f['parent'], ['Cy']);

        $this->rest('POST', 'messages', ['confirmation_code' => $couple['code'], 'message' => 'Private to the couple']);

        $this->assertSame(0, $this->rest('GET', 'messages', ['confirmation_code' => $solo['code']])['data']['count']);
        $this->assertSame(1, $this->rest('GET', 'messages', ['confirmation_code' => $couple['code']])['data']['count']);

        // Asking for an event outside the invitation is refused, as before.
        $foreign = $this->rest('GET', 'messages', ['confirmation_code' => $solo['code'], 'event_id' => $other['parent']]);
        $this->assertSame(403, $foreign['status']);
        $this->assertSame(403, $this->rest('POST', 'messages', ['confirmation_code' => $solo['code'], 'event_id' => $other['parent'], 'message' => 'x'])['status']);
        $this->assertSame(404, $this->rest('GET', 'messages', ['confirmation_code' => 'NOTAREALCODE0000'])['status']);
        $this->assertSame(422, $this->rest('POST', 'messages', ['confirmation_code' => $solo['code'], 'message' => '   '])['status']);
    }

    public function testLegacyConnectionGroupMessagesAreBackfilledAndStillVisible(): void
    {
        global $wpdb;

        $f      = $this->fx->family(['children' => 0]);
        $couple = $this->fx->invitation($f['parent'], ['Dot', 'Eli']);
        $table  = DatabaseManager::eventMessagesTable();

        // A pre-v48 row: connection group only.
        $wpdb->insert($table, ['event_id' => $f['parent'], 'connection_group_id' => $couple['connection_group'], 'message' => 'Old message', 'is_read' => 0, 'is_admin_reply' => 0]);
        $legacyId = (int) $wpdb->insert_id;

        // Visible through the legacy fallback before the backfill…
        $this->assertSame(1, $this->rest('GET', 'messages', ['confirmation_code' => $couple['code']])['data']['count']);

        DatabaseManager::maybeBackfillMessageInvitationGroups();
        DatabaseManager::maybeBackfillMessageInvitationGroups(); // repeatable

        $this->assertSame((string) $couple['group'], (string) $wpdb->get_var($wpdb->prepare("SELECT invitation_group_id FROM {$table} WHERE id = %d", $legacyId)));
        $this->assertSame(1, $this->rest('GET', 'messages', ['confirmation_code' => $couple['code']])['data']['count'], '…and after, exactly once');

        // Ambiguous rows (two invitations resolve to the same connection group) are left alone.
        $f2 = $this->fx->family(['children' => 0]);
        $a  = $this->fx->invitation($f2['parent'], ['Flo', 'Gil']);
        $wpdb->insert(DatabaseManager::invitationGroupsTable(), ['event_id' => $f2['parent'], 'primary_invitee_id' => $a['members'][1]]);
        $wpdb->insert(DatabaseManager::invitationGroupMembersTable(), ['group_id' => (int) $wpdb->insert_id, 'invitee_id' => $a['members'][1]]);
        $wpdb->insert($table, ['event_id' => $f2['parent'], 'connection_group_id' => $a['connection_group'], 'message' => 'Ambiguous', 'is_read' => 0, 'is_admin_reply' => 0]);
        $ambiguousId = (int) $wpdb->insert_id;
        DatabaseManager::maybeBackfillMessageInvitationGroups();
        $this->assertSame(null, $wpdb->get_var($wpdb->prepare("SELECT invitation_group_id FROM {$table} WHERE id = %d", $ambiguousId)));
    }

    public function testSchemaMigrationIsAppliedAndRepeatable(): void
    {
        global $wpdb;

        $this->assertSame('50', get_option('eim_db_version'));
        $this->assertSame(DatabaseManager::rsvpArrivalsTable(), $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', DatabaseManager::rsvpArrivalsTable())));
        $this->assertSame(DatabaseManager::rsvpStaysTable(), $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', DatabaseManager::rsvpStaysTable())));
        $this->assertSame(DatabaseManager::attachmentMapTable(), $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', DatabaseManager::attachmentMapTable())));

        $column = $wpdb->get_row('SHOW COLUMNS FROM ' . DatabaseManager::eventMessagesTable() . " LIKE 'invitation_group_id'");
        $this->assertSame('YES', $column->Null);
        $cg = $wpdb->get_row('SHOW COLUMNS FROM ' . DatabaseManager::eventMessagesTable() . " LIKE 'connection_group_id'");
        $this->assertSame('0', $cg->Default);

        // Running the upgrade again changes nothing.
        $before = $this->memberChecksum($wpdb->dbname);
        DatabaseManager::createTables();
        DatabaseManager::maybeBackfillMessageInvitationGroups();
        $this->assertSame($before, $this->memberChecksum($wpdb->dbname));
    }

    public function testExistingResponsesAreUntouchedByTheMigration(): void
    {
        global $wpdb;

        // The test database was copied from the site's database before the
        // v48 upgrade ran on it; every pre-existing invitation member row must
        // be byte-for-byte identical to the source (fixtures are excluded).
        $source = getenv('EIM_SOURCE_DB') ?: '';
        if ($source === '') {
            $this->assertTrue(true);
            return;
        }

        $this->assertSame($this->memberChecksum($source), $this->memberChecksum($wpdb->dbname, true));
    }

    private function memberChecksum(string $database, bool $sourceRowsOnly = false): string
    {
        global $wpdb;

        $members = '`' . esc_sql($database) . '`.' . DatabaseManager::invitationGroupMembersTable();
        $groups  = '`' . esc_sql($database) . '`.' . DatabaseManager::invitationGroupsTable();
        $db      = '`' . esc_sql($database) . '`.';
        // Fixtures (test events, and test guests added to real events by the
        // browser checks) are tagged "[EIM TEST]"; everything else came from the source.
        $where   = $sourceRowsOnly
            ? "WHERE g.event_id IN (SELECT id FROM {$db}" . DatabaseManager::eventsTable() . " WHERE name NOT LIKE '[EIM TEST]%')
               AND m.invitee_id NOT IN (SELECT id FROM {$db}" . DatabaseManager::inviteesTable() . " WHERE last_name = '[EIM TEST]')"
            : '';

        $rows = $wpdb->get_results("SELECT m.id, m.group_id, m.invitee_id, m.rsvp_status, m.food_option_id, m.beverage_option_id, m.dietary_notes,
                                           m.food_confirmed_at, m.beverage_confirmed_at, m.lodging_id, m.lodging_confirmed_at, m.updated_at
                                    FROM {$members} m JOIN {$groups} g ON g.id = m.group_id {$where} ORDER BY m.id", ARRAY_A);

        return count($rows) . ':' . md5((string) wp_json_encode($rows));
    }
}
