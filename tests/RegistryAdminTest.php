<?php

declare(strict_types=1);

namespace EventsInviteManager\Tests;

use EventsInviteManager\Admin\AdminMenu;
use EventsInviteManager\Admin\Pages\EventsManager\SubPages\RegistryIntegrationsPage;
use EventsInviteManager\Services\Registry\RegistryScheduler;
use EventsInviteManager\Services\Registry\RegistrySettings;
use EventsInviteManager\Services\Registry\RegistryStore;
use EventsInviteManager\Services\Registry\RegistrySyncService;

require_once __DIR__ . '/RegistryTestCase.php';

/** Thrown in place of a redirect's exit. */
final class RedirectThrown extends \RuntimeException
{
}

/** Thrown in place of wp_die(). */
final class DieThrown extends \RuntimeException
{
}

/**
 * The integrations admin: capability and nonce checks, cooldown, and what
 * saving, disabling and deleting do to schedules and stored data.
 */
final class RegistryAdminTest extends RegistryTestCase
{
    /** @var int[] */
    private array $userIds = [];

    private int $previousUser = 0;

    private array $savedRequest = [];

    public function setUp(): void
    {
        parent::setUp();

        $this->previousUser = get_current_user_id();
        $this->savedRequest = [$_GET, $_POST, $_REQUEST];

        add_filter('wp_redirect', [$this, 'throwRedirect'], PHP_INT_MAX);
        add_filter('wp_die_handler', [$this, 'dieHandler'], PHP_INT_MAX);
        add_filter('wp_die_ajax_handler', [$this, 'dieHandler'], PHP_INT_MAX);
    }

    public function tearDown(): void
    {
        remove_filter('wp_redirect', [$this, 'throwRedirect'], PHP_INT_MAX);
        remove_filter('wp_die_handler', [$this, 'dieHandler'], PHP_INT_MAX);
        remove_filter('wp_die_ajax_handler', [$this, 'dieHandler'], PHP_INT_MAX);
        remove_filter('wp_doing_ajax', '__return_true');
        [$_GET, $_POST, $_REQUEST] = $this->savedRequest;
        wp_set_current_user($this->previousUser);

        require_once ABSPATH . 'wp-admin/includes/user.php';
        foreach ($this->userIds as $id) {
            wp_delete_user($id);
        }

        parent::tearDown();
    }

    public function throwRedirect(string $location): string
    {
        throw new RedirectThrown($location);
    }

    public function dieHandler(): callable
    {
        return static function ($message = ''): void {
            throw new DieThrown(is_string($message) ? $message : 'died');
        };
    }

    public function testOnlyAdministratorsCanAct(): void
    {
        $integration = $this->integration();
        $this->actAs('subscriber');
        $this->post('sync_registry_integration', ['integration_id' => $integration['id'], '_wpnonce' => wp_create_nonce('eim_sync_registry_integration_' . $integration['id'])]);

        // processFormSubmissions returns early: nothing queued, no redirect.
        $this->adminMenu()->processFormSubmissions();
        $this->assertSame(RegistryStore::defaultStatus()['state'], $this->services()['store']->status($integration['id'])['state']);
        $this->assertSame([], $this->registryCronEvents());

        // The AJAX endpoints refuse too.
        $json = $this->ajax('handleAjaxStatus', ['integration_id' => $integration['id'], 'nonce' => wp_create_nonce('eim_registry_status_nonce')]);
        $this->assertSame(false, $json['success']);
        $json = $this->ajax('handleAjaxSearchItems', ['integration_id' => $integration['id'], 'nonce' => wp_create_nonce('eim_search_registry_gifts_nonce')]);
        $this->assertSame(false, $json['success']);
    }

    public function testManualSyncNeedsANonceAndIsQueuedWithACooldown(): void
    {
        $integration = $this->integration();
        $id          = $integration['id'];
        $this->actAs('administrator');

        $this->post('sync_registry_integration', ['integration_id' => $id, '_wpnonce' => 'forged']);
        $this->expectDie(fn() => $this->page()->handleAction('sync_registry_integration'));
        $this->assertSame([], $this->registryCronEvents());

        $this->post('sync_registry_integration', ['integration_id' => $id, '_wpnonce' => wp_create_nonce('eim_sync_registry_integration_' . $id)]);
        $location = $this->expectRedirect(fn() => $this->page()->handleAction('sync_registry_integration'));
        $this->assertTrue(str_contains($location, 'eim_message=registry_sync_queued'), $location);
        $this->assertTrue(wp_next_scheduled(RegistryScheduler::HOOK_ONCE, [$id]) !== false);
        // The click only queues: the request runs in WP-Cron.
        $this->assertSame([], $this->httpLog);

        // The queued job runs; another click inside the cooldown is refused.
        $this->queueGiftList();
        $this->services()['sync']->runOnce($id);
        $location = $this->expectRedirect(fn() => $this->page()->handleAction('sync_registry_integration'));
        $this->assertTrue(str_contains($location, 'eim_error=registry_sync_cooldown'), $location);

        // A nonce for another integration doesn't work for this one.
        $other = $this->integration([], ['name' => 'Other', 'registry_url' => 'https://www.myregistry.com/Visitors/?registryId=7000002']);
        $this->post('sync_registry_integration', ['integration_id' => $other['id'], '_wpnonce' => wp_create_nonce('eim_sync_registry_integration_' . $id)]);
        $this->expectDie(fn() => $this->page()->handleAction('sync_registry_integration'));
    }

    public function testSavingValidatesAndSchedules(): void
    {
        $this->actAs('administrator');
        $nonce = wp_create_nonce('eim_save_registry_integration');
        $f     = $this->fx->family(['children' => 1]);

        $this->post('save_registry_integration', ['_wpnonce' => $nonce, 'name' => 'Ours', 'registry_url' => 'https://example.com/5548078', 'enabled' => '1']);
        $this->assertTrue(str_contains($this->expectRedirect(fn() => $this->page()->handleAction('save_registry_integration')), 'eim_error=registry_url_invalid'));

        $this->post('save_registry_integration', ['_wpnonce' => $nonce, 'name' => '', 'registry_url' => self::FIXTURE_URL]);
        $this->assertTrue(str_contains($this->expectRedirect(fn() => $this->page()->handleAction('save_registry_integration')), 'eim_error=registry_name_required'));

        $this->post('save_registry_integration', ['_wpnonce' => $nonce, 'name' => 'Ours', 'registry_url' => self::FIXTURE_URL, 'enabled' => '1', 'interval' => 'thirty_minutes', 'event_ids' => [$f['children'][0]]]);
        $this->assertTrue(str_contains($this->expectRedirect(fn() => $this->page()->handleAction('save_registry_integration')), 'eim_message=registry_integration_created'));

        $settings = new RegistrySettings();
        $saved    = $settings->findByRegistryId(self::REGISTRY_ID);
        $this->assertSame([$f['children'][0]], $saved['event_ids'], 'only the chosen event');
        $this->assertSame('thirty_minutes', $saved['interval']);
        $this->assertSame([RegistryScheduler::SCHEDULE_30], array_column($this->registryCronEvents(), 'schedule'));

        // The same registry twice is refused.
        $this->post('save_registry_integration', ['_wpnonce' => $nonce, 'name' => 'Again', 'registry_url' => 'https://www.myregistry.com/Visitors/?registryId=' . self::REGISTRY_ID]);
        $this->assertTrue(str_contains($this->expectRedirect(fn() => $this->page()->handleAction('save_registry_integration')), 'eim_error=registry_duplicate'));
        $this->assertSame(1, count($settings->all()));

        $this->post('save_registry_integration', ['_wpnonce' => 'forged', 'name' => 'X', 'registry_url' => self::FIXTURE_URL]);
        $this->expectDie(fn() => $this->page()->handleAction('save_registry_integration'));
    }

    public function testChangingTheRegistryForgetsTheOldOne(): void
    {
        $integration = $this->integration();
        $id          = $integration['id'];
        $s           = $this->services();
        $this->queueGiftList();
        $s['sync']->run($id, 'scheduled');
        $s['store']->saveMetadata(self::REGISTRY_ID, 9000001, 'Old note', []);
        $this->actAs('administrator');

        $this->post('save_registry_integration', [
            '_wpnonce'       => wp_create_nonce('eim_save_registry_integration'),
            'integration_id' => $id,
            'name'           => 'Changed',
            'registry_url'   => 'https://www.myregistry.com/Visitors/?registryId=7000002',
            'enabled'        => '1',
        ]);
        $this->expectRedirect(fn() => $this->page()->handleAction('save_registry_integration'));

        $this->assertSame(false, get_option(RegistryStore::SNAPSHOT_PREFIX . $id));
        $this->assertSame(false, get_option(RegistryStore::STATUS_PREFIX . $id));
        $this->assertSame([], $s['store']->metadata(self::REGISTRY_ID));
    }

    public function testDisablingAndDeleting(): void
    {
        $integration = $this->integration();
        $id          = $integration['id'];
        $s           = $this->services();
        $s['scheduler']->reconcile();
        $this->queueGiftList();
        $s['sync']->run($id, 'scheduled');
        $this->actAs('administrator');

        $this->post('toggle_registry_integration', ['integration_id' => $id, 'enable' => '', '_wpnonce' => wp_create_nonce('eim_toggle_registry_integration_' . $id)]);
        $this->assertTrue(str_contains($this->expectRedirect(fn() => $this->page()->handleAction('toggle_registry_integration')), 'registry_integration_disabled'));
        $this->assertSame([], $this->registryCronEvents());
        $this->assertSame(7, count($s['store']->snapshot($s['settings']->find($id))['gifts']), 'data kept while disabled');

        $_POST = [];
        $_GET  = ['id' => (string) $id, '_wpnonce' => 'forged'];
        $this->expectDie(fn() => $this->page()->handleAction('delete_registry_integration'));

        $_GET['_wpnonce'] = wp_create_nonce('eim_delete_registry_integration_' . $id);
        $this->assertTrue(str_contains($this->expectRedirect(fn() => $this->page()->handleAction('delete_registry_integration')), 'registry_integration_deleted'));
        $this->assertSame(null, $s['settings']->find($id));
        $this->assertSame([], array_values(array_diff($this->registryOptionNames(), [RegistrySettings::OPTION_INTEGRATIONS])));
        $this->assertSame([], $this->registryCronEvents());
    }

    public function testEventAssignmentsFromTheEventScreen(): void
    {
        $first  = $this->integration();
        $second = $this->integration([], ['name' => 'Second', 'registry_url' => 'https://www.myregistry.com/Visitors/?registryId=7000002']);
        $f      = $this->fx->family(['children' => 1]);
        $event  = $f['parent'];
        $this->actAs('administrator');

        $this->post('save_event_registry_sources', [
            'event_id'                 => $event,
            'registry_integration_ids' => [$second['id'], 999],
            'include_local_gifts'      => '1',
            '_wpnonce'                 => wp_create_nonce('eim_save_event_registry_sources_' . $event),
        ]);
        $location = $this->expectRedirect(fn() => $this->page()->handleAction('save_event_registry_sources'));
        $this->assertTrue(str_contains($location, 'event_registry_sources_saved'), $location);

        $settings = new RegistrySettings();
        $this->assertSame([], $settings->find($first['id'])['event_ids']);
        $this->assertSame([$event], $settings->find($second['id'])['event_ids']);
        $this->assertSame(true, $settings->includeLocalGifts($event));
        // Other events are untouched.
        $this->assertSame([], $settings->assignedToEvent($f['children'][0]));

        $this->post('save_event_registry_sources', ['event_id' => $event, '_wpnonce' => 'forged']);
        $this->expectDie(fn() => $this->page()->handleAction('save_event_registry_sources'));
    }

    public function testGiftDetailsAndCategories(): void
    {
        global $wpdb;

        $integration = $this->integration();
        $id          = $integration['id'];
        $this->queueGiftList();
        $this->services()['sync']->run($id, 'scheduled');
        $this->actAs('administrator');

        $wpdb->insert(\EventsInviteManager\Database\DatabaseManager::categoriesTable(), ['name' => '[EIM TEST] Kitchen', 'slug' => 'eim-test-kitchen-' . wp_generate_password(6, false, false)]);
        $categoryId = (int) $wpdb->insert_id;

        try {
            $this->post('save_registry_gift_meta', [
                'integration_id' => $id,
                'gift_id'        => 9000001,
                'description'    => 'Our favourite',
                'category_ids'   => [$categoryId, 987654],
                '_wpnonce'       => wp_create_nonce('eim_save_registry_gift_meta_' . $id . '_9000001'),
            ]);
            $this->expectRedirect(fn() => $this->page()->handleAction('save_registry_gift_meta'));
            $meta = $this->services()['store']->metadata(self::REGISTRY_ID)[9000001];
            $this->assertSame('Our favourite', $meta['description']);
            $this->assertSame([$categoryId], $meta['category_ids'], 'unknown categories dropped');

            // Only gifts in the snapshot can be described.
            $this->post('save_registry_gift_meta', ['integration_id' => $id, 'gift_id' => 1, '_wpnonce' => wp_create_nonce('eim_save_registry_gift_meta_' . $id . '_1')]);
            $this->assertTrue(str_contains($this->expectRedirect(fn() => $this->page()->handleAction('save_registry_gift_meta')), 'registry_gift_not_found'));

            // The admin list filters by category, including "Uncategorized".
            $service = $this->services()['service'];
            $this->assertSame([9000001], array_column($service->adminItems($integration, ['category' => (string) $categoryId]), 'gift_id'));
            $this->assertSame(6, count($service->adminItems($integration, ['category' => 'uncategorized'])));
            $this->assertSame(7, count($service->adminItems($integration)), 'all items by default, purchased included');
            $this->assertSame([9000003], array_column($service->adminItems($integration, ['status' => 'purchased']), 'gift_id'));
            $this->assertSame([9000006], array_column($service->adminItems($integration, ['status' => 'needs_review']), 'gift_id'));
            $prices = array_column($service->adminItems($integration, ['sort' => 'price', 'order' => 'desc']), 'price_minor');
            $this->assertSame(34995, $prices[0]);
        } finally {
            $wpdb->delete(\EventsInviteManager\Database\DatabaseManager::categoriesTable(), ['id' => $categoryId]);
        }
    }

    public function testTheStatusEndpointReportsWithoutSecrets(): void
    {
        $integration = $this->integration();
        $this->httpQueue = [$this->response(403, '', [])];
        $this->services()['sync']->run($integration['id'], 'scheduled');
        $this->actAs('administrator');

        $json = $this->ajax('handleAjaxStatus', ['integration_id' => $integration['id'], 'nonce' => 'forged']);
        $this->assertSame('die', $json['died'] ?? null);

        $json = $this->ajax('handleAjaxStatus', ['integration_id' => $integration['id'], 'nonce' => wp_create_nonce('eim_registry_status_nonce')]);
        $this->assertSame(true, $json['success']);
        $this->assertSame('error', $json['data']['state']);
        $this->assertTrue(str_contains($json['data']['html'], 'anonymous access'), 'the bounded error is shown to admins');
    }

    // ── Helpers ──────────────────────────────────────────────────────────────

    private function actAs(string $role): void
    {
        $id = wp_insert_user([
            'user_login' => 'eimtest_' . $role . '_' . wp_generate_password(6, false, false),
            'user_pass'  => wp_generate_password(24),
            'user_email' => 'eimtest.' . wp_generate_password(6, false, false) . '@example.test',
            'role'       => $role,
        ]);
        $this->assertTrue(is_int($id), 'user created');
        $this->userIds[] = $id;
        wp_set_current_user($id);
    }

    private function post(string $action, array $fields): void
    {
        $_GET     = ['page' => AdminMenu::PAGE_EVENTS_MANAGER, 'tab' => AdminMenu::TAB_GIFTS, 'view' => 'integrations'];
        $_POST    = ['eim_action' => $action] + $fields;
        $_REQUEST = $_POST + $_GET;
    }

    private function page(): RegistryIntegrationsPage
    {
        $s = $this->services();

        return new RegistryIntegrationsPage($s['service'], $s['sync'], $s['scheduler']);
    }

    private function adminMenu(): AdminMenu
    {
        $s = $this->services();

        return new AdminMenu($s['service'], $s['sync'], $s['scheduler']);
    }

    private function expectRedirect(callable $action): string
    {
        try {
            $action();
        } catch (RedirectThrown $e) {
            return $e->getMessage();
        }

        throw new AssertionFailed('expected a redirect');
    }

    private function expectDie(callable $action): void
    {
        try {
            $action();
        } catch (DieThrown) {
            $this->assertions++;
            return;
        } catch (RedirectThrown $e) {
            throw new AssertionFailed('expected wp_die, got a redirect to ' . $e->getMessage());
        }

        throw new AssertionFailed('expected wp_die');
    }

    /** Calls an AJAX handler and returns its JSON (or ['died' => 'die'] when it died without JSON). */
    private function ajax(string $method, array $query): array
    {
        add_filter('wp_doing_ajax', '__return_true');
        $_GET     = $query;
        $_REQUEST = $query;
        ob_start();

        try {
            $this->page()->{$method}();
        } catch (DieThrown) {
            // wp_send_json*() ends with wp_die() when doing AJAX.
        } finally {
            $output = (string) ob_get_clean();
            remove_filter('wp_doing_ajax', '__return_true');
        }

        $decoded = json_decode($output, true);

        return is_array($decoded) ? $decoded : ['died' => 'die', 'output' => $output];
    }
}
