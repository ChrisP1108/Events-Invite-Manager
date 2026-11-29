<?php

declare(strict_types=1);

namespace EventsInviteManager\Tests;

/**
 * Minimal assertion helpers and REST plumbing (no PHPUnit dependency).
 */
abstract class TestCase
{
    public int $assertions = 0;

    /** @var string[] */
    public array $failures = [];

    protected Fixtures $fx;

    public function setUp(): void
    {
        $this->fx = new Fixtures();
    }

    public function tearDown(): void
    {
        $this->fx->cleanup();
    }

    protected function assertTrue(mixed $value, string $message = ''): void
    {
        $this->assertions++;
        if ($value !== true) {
            throw new AssertionFailed($message !== '' ? $message : 'Expected true, got ' . var_export($value, true));
        }
    }

    protected function assertFalse(mixed $value, string $message = ''): void
    {
        $this->assertions++;
        if ($value !== false) {
            throw new AssertionFailed($message !== '' ? $message : 'Expected false, got ' . var_export($value, true));
        }
    }

    protected function assertSame(mixed $expected, mixed $actual, string $message = ''): void
    {
        $this->assertions++;
        if ($expected !== $actual) {
            throw new AssertionFailed(($message !== '' ? $message . ': ' : '')
                . 'expected ' . var_export($expected, true) . ', got ' . var_export($actual, true));
        }
    }

    protected function assertArrayHasKey(string|int $key, array $array, string $message = ''): void
    {
        $this->assertions++;
        if (!array_key_exists($key, $array)) {
            throw new AssertionFailed(($message !== '' ? $message . ': ' : '') . "missing key {$key}; keys: " . implode(', ', array_keys($array)));
        }
    }

    /**
     * Dispatches a REST request through the real server (routing, args, callbacks).
     *
     * @return array{status: int, data: array}
     */
    protected function rest(string $method, string $route, array $params = []): array
    {
        $request = new \WP_REST_Request($method, '/eim/v1/' . ltrim($route, '/'));

        if ($method === 'GET') {
            $request->set_query_params($params);
        } else {
            $request->set_header('Content-Type', 'application/json');
            $request->set_body((string) wp_json_encode($params));
        }

        // Each test gets a fresh write budget.
        foreach (['rsvp_bundle', 'messages'] as $action) {
            if (isset($params['confirmation_code'])) {
                delete_transient('eim_throttle_' . $action . '_' . md5((string) $params['confirmation_code']));
            }
        }

        $response = rest_do_request($request);
        $data     = $response->get_data();

        return ['status' => $response->get_status(), 'data' => is_array($data) ? $data : []];
    }

    /** GET /rsvp-bundle, asserting success. */
    protected function bundle(string $code): array
    {
        $response = $this->rest('GET', 'rsvp-bundle', ['confirmation_code' => $code]);
        $this->assertSame(200, $response['status'], 'GET rsvp-bundle');

        return $response['data'];
    }

    /** POST /rsvp-bundle with the current revision. */
    protected function save(string $code, array $body, bool $withRevision = true): array
    {
        if ($withRevision && !array_key_exists('expected_revision', $body)) {
            $body['expected_revision'] = $this->bundle($code)['revision'];
        }

        return $this->rest('POST', 'rsvp-bundle', ['confirmation_code' => $code] + $body);
    }

    /** One event's members keyed by invitee ID, from a bundle payload. */
    protected static function eventMembers(array $bundle, int $eventId): array
    {
        foreach ($bundle['events'] as $event) {
            if ($event['event_id'] === $eventId) {
                return array_column($event['members'], null, 'invitee_id');
            }
        }

        throw new AssertionFailed("Event {$eventId} not in bundle");
    }

    protected static function event(array $bundle, int $eventId): array
    {
        foreach ($bundle['events'] as $event) {
            if ($event['event_id'] === $eventId) {
                return $event;
            }
        }

        throw new AssertionFailed("Event {$eventId} not in bundle");
    }
}

final class AssertionFailed extends \RuntimeException
{
}
