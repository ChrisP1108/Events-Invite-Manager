<?php

declare(strict_types=1);

namespace EventsInviteManager\Tests;

use EventsInviteManager\Services\Registry\MyRegistryClient;
use EventsInviteManager\Services\Registry\RegistryScheduler;
use EventsInviteManager\Services\Registry\RegistryService;
use EventsInviteManager\Services\Registry\RegistrySettings;
use EventsInviteManager\Services\Registry\RegistryStore;
use EventsInviteManager\Services\Registry\RegistrySyncLock;
use EventsInviteManager\Services\Registry\RegistrySyncService;

/**
 * Shared plumbing for the MyRegistry tests.
 *
 * Every outbound HTTP request is intercepted with `pre_http_request`: queued
 * mock responses are served in order and anything else is blocked (answered
 * with a WP_Error) and recorded in `$unexpectedHttp`, so no test can reach
 * MyRegistry or any other host. The plugin's `eim_registry_*` options and
 * cron events are saved before each test and restored afterwards.
 *
 * Not matched by tests/run.php (its name doesn't end in "Test.php"); the
 * registry test files require it.
 */
abstract class RegistryTestCase extends TestCase
{
    /** The fixture's (fictional) registry ID. */
    protected const REGISTRY_ID = 7000001;

    protected const FIXTURE_URL = 'https://www.myregistry.com/wedding-registry/test-couple/7000001';

    /** @var array<int, array|\WP_Error|callable> Responses served in order. */
    protected array $httpQueue = [];

    /** @var array<int, array{method: string, url: string, headers: array, body: mixed}> */
    protected array $httpLog = [];

    /** @var array<int, string> Requests that weren't expected. */
    protected array $unexpectedHttp = [];

    /** Seconds since the epoch, as the services see it. */
    protected int $now;

    /** @var array<string, mixed> */
    private array $savedOptions = [];

    private array $savedCron = [];

    /** @var callable */
    private $httpFilter;

    public function setUp(): void
    {
        parent::setUp();

        $this->now = time();
        $this->saveRegistryState();
        $this->wipeRegistryState();

        $this->httpFilter = function ($pre, array $args, string $url) {
            $this->httpLog[] = [
                'method'  => strtoupper((string) ($args['method'] ?? 'GET')),
                'url'     => $url,
                'headers' => (array) ($args['headers'] ?? []),
                'args'    => $args,
                'body'    => isset($args['body']) && is_string($args['body']) ? json_decode($args['body'], true) : null,
            ];

            if ($this->httpQueue === []) {
                $this->unexpectedHttp[] = strtoupper((string) ($args['method'] ?? 'GET')) . ' ' . $url;

                return new \WP_Error('eim_test_blocked', 'Outbound HTTP is blocked in tests.');
            }

            $next = array_shift($this->httpQueue);

            return is_callable($next) ? $next($args, $url) : $next;
        };

        add_filter('pre_http_request', $this->httpFilter, 1, 3);
        add_filter('eim_registry_spawn_cron', '__return_false');
    }

    public function tearDown(): void
    {
        remove_filter('pre_http_request', $this->httpFilter, 1);
        remove_filter('eim_registry_spawn_cron', '__return_false');

        try {
            $this->wipeRegistryState();
            $this->restoreRegistryState();
        } finally {
            parent::tearDown();
        }
    }

    // ── Services ─────────────────────────────────────────────────────────────

    /**
     * Fresh services sharing one clock that reads `$this->now`.
     *
     * @return array{settings: RegistrySettings, store: RegistryStore, scheduler: RegistryScheduler, service: RegistryService, sync: RegistrySyncService, lock: RegistrySyncLock}
     */
    protected function services(): array
    {
        $clock     = fn(): int => $this->now;
        $settings  = new RegistrySettings();
        $store     = new RegistryStore();
        $scheduler = new RegistryScheduler($settings);
        $lock      = new RegistrySyncLock($clock);

        return [
            'settings'  => $settings,
            'store'     => $store,
            'scheduler' => $scheduler,
            'lock'      => $lock,
            'service'   => new RegistryService($settings, $store, $clock),
            'sync'      => new RegistrySyncService($settings, $store, $lock, $scheduler, new MyRegistryClient(), null, $clock),
        ];
    }

    /**
     * Saves an integration and returns it.
     *
     * @param int[] $eventIds
     */
    protected function integration(array $eventIds = [], array $overrides = []): array
    {
        $saved = (new RegistrySettings())->save(0, $overrides + [
            'name'         => 'Test registry',
            'registry_url' => self::FIXTURE_URL,
            'enabled'      => true,
            'interval'     => RegistrySettings::INTERVAL_HOURLY,
            'event_ids'    => $eventIds,
        ]);

        $this->assertSame(null, $saved['error'], 'integration saved');

        return $saved['integration'];
    }

    // ── Fixture data ─────────────────────────────────────────────────────────

    /** `structuredContent.data` from the sanitized fixture, optionally changed. */
    protected function fixtureData(?callable $change = null): array
    {
        $fixture = json_decode((string) file_get_contents(__DIR__ . '/fixtures/myregistry-list-gifts.json'), true);
        $data    = $fixture['data'];

        return $change !== null ? $change($data) : $data;
    }

    // ── Mock HTTP ────────────────────────────────────────────────────────────

    /**
     * Queues the whole conversation for one successful read: initialize,
     * notifications/initialized, tools/call.
     */
    protected function queueGiftList(?array $data = null, array $options = []): void
    {
        $data ??= $this->fixtureData();
        $session = $options['session'] ?? null;

        $this->httpQueue[] = $this->sse(['jsonrpc' => '2.0', 'id' => 1, 'result' => $this->initializeResult($options['version'] ?? MyRegistryClient::PROTOCOL_VERSION)], 200, $session !== null ? ['Mcp-Session-Id' => $session] : []);
        $this->httpQueue[] = $this->accepted();
        $this->httpQueue[] = $this->sse(['jsonrpc' => '2.0', 'id' => 2, 'result' => $this->toolResult($data)]);

        if ($session !== null) {
            $this->httpQueue[] = $this->response(200, '', []);
        }
    }

    protected function initializeResult(string $version = MyRegistryClient::PROTOCOL_VERSION): array
    {
        return [
            'protocolVersion' => $version,
            'capabilities'    => ['tools' => ['listChanged' => true]],
            'serverInfo'      => ['name' => 'Mock MyRegistry', 'version' => '1'],
        ];
    }

    protected function toolResult(array $data, bool $isError = false): array
    {
        return [
            'content'           => [['type' => 'text', 'text' => (is_array($data['gifts'] ?? null) ? count($data['gifts']) : 0) . ' gift(s) shown in the gift list widget.']],
            'structuredContent' => ['data' => $data],
            'isError'           => $isError,
        ];
    }

    /** An SSE response carrying one or more JSON-RPC messages. */
    protected function sse(array $message, int $status = 200, array $headers = [], array $more = []): array
    {
        $body = '';
        foreach ([$message, ...$more] as $item) {
            $body .= "event: message\ndata: " . wp_json_encode($item) . "\n\n";
        }

        return $this->response($status, $body, ['Content-Type' => 'text/event-stream'] + $headers);
    }

    protected function json(array $message, int $status = 200, array $headers = []): array
    {
        return $this->response($status, (string) wp_json_encode($message), ['Content-Type' => 'application/json'] + $headers);
    }

    protected function accepted(): array
    {
        return $this->response(202, '', []);
    }

    protected function response(int $status, string $body, array $headers): array
    {
        return [
            'headers'  => array_change_key_case($headers, CASE_LOWER),
            'body'     => $body,
            'response' => ['code' => $status, 'message' => get_status_header_desc($status)],
            'cookies'  => [],
            'filename' => null,
        ];
    }

    protected function assertNoUnexpectedHttp(): void
    {
        $this->assertSame([], $this->unexpectedHttp, 'unexpected outbound HTTP');
    }

    // ── Options and cron isolation ───────────────────────────────────────────

    /** Names of the plugin's registry options currently stored. */
    protected function registryOptionNames(): array
    {
        global $wpdb;

        return $wpdb->get_col($wpdb->prepare(
            "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s",
            $wpdb->esc_like(RegistryStore::OWNED_PREFIX) . '%'
        ));
    }

    /** Registry cron events as [hook, args, recurrence]. */
    protected function registryCronEvents(): array
    {
        $events = [];

        foreach ((array) _get_cron_array() as $timestamp => $hooks) {
            foreach ((array) $hooks as $hook => $entries) {
                if (!str_starts_with((string) $hook, 'eim_registry_')) {
                    continue;
                }
                foreach ((array) $entries as $entry) {
                    $events[] = ['hook' => $hook, 'args' => $entry['args'], 'schedule' => $entry['schedule'] ?: null, 'timestamp' => (int) $timestamp];
                }
            }
        }

        return $events;
    }

    private function saveRegistryState(): void
    {
        foreach ($this->registryOptionNames() as $name) {
            $this->savedOptions[$name] = get_option($name);
        }

        $this->savedCron = $this->registryCronEvents();
    }

    private function wipeRegistryState(): void
    {
        RegistryScheduler::clearAll();
        RegistryStore::deleteAllOwnedData();
        wp_cache_delete('alloptions', 'options');
        wp_cache_delete('notoptions', 'options');
    }

    private function restoreRegistryState(): void
    {
        foreach ($this->savedOptions as $name => $value) {
            update_option($name, $value, false);
        }

        foreach ($this->savedCron as $event) {
            if ($event['schedule'] !== null) {
                wp_schedule_event($event['timestamp'], $event['schedule'], $event['hook'], $event['args']);
            } else {
                wp_schedule_single_event($event['timestamp'], $event['hook'], $event['args']);
            }
        }
    }
}
