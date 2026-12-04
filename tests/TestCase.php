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

    /**
     * POST /rsvp-bundle with the current revision.
     *
     * Unless `$strict`, answers the questions every attending guest must
     * answer and that a test doesn't care about: dietary needs ("none") for
     * guests marked attending, and — for guests attending anything after the
     * save without one — arrival ("not sure yet") and stay ("prefer not to
     * disclose", when the invitation asks). Pass `$strict = true` to test the
     * requirements themselves.
     */
    protected function save(string $code, array $body, bool $withRevision = true, bool $strict = false): array
    {
        $current = $this->bundle($code);

        if ($withRevision && !array_key_exists('expected_revision', $body)) {
            $body['expected_revision'] = $current['revision'];
        }

        if (!$strict) {
            $body = $this->withDefaultAnswers($current, $body);
        }

        return $this->rest('POST', 'rsvp-bundle', ['confirmation_code' => $code] + $body);
    }

    private function withDefaultAnswers(array $current, array $body): array
    {
        $attending = [];

        foreach ($current['events'] as $event) {
            foreach ($event['members'] as $m) {
                if ($m['rsvp_status'] === 'attending') {
                    $attending[$m['invitee_id']] = true;
                }
            }
        }

        foreach ($body['events'] ?? [] as $e => $event) {
            foreach ($event['members'] ?? [] as $i => $m) {
                $status = $m['rsvp_status'] ?? null;
                if ($status === 'attending') {
                    $attending[$m['invitee_id']] = true;
                    $body['events'][$e]['members'][$i] += ['dietary_notes' => ''];
                } elseif ($status === 'declined') {
                    // Recomputed below from the whole family.
                }
            }
        }

        // Attending anything after the save = attending in an event the body
        // doesn't change, or attending in the body.
        $after = [];
        foreach ($current['events'] as $event) {
            $sent = null;
            foreach ($body['events'] ?? [] as $candidate) {
                if (($candidate['event_id'] ?? 0) === $event['event_id']) {
                    $sent = array_column($candidate['members'] ?? [], 'rsvp_status', 'invitee_id');
                }
            }
            foreach ($event['members'] as $m) {
                $status = $sent[$m['invitee_id']] ?? $m['rsvp_status'];
                if ($status === 'attending') {
                    $after[$m['invitee_id']] = true;
                }
            }
        }

        $members      = array_column($current['members'], null, 'invitee_id');
        $hasArrival   = array_column($body['arrivals'] ?? [], null, 'invitee_id');
        $hasStay      = array_column($body['stays'] ?? [], null, 'invitee_id');

        foreach (array_keys($after) as $id) {
            if (!isset($hasArrival[$id]) && ($members[$id]['arrival']['status'] ?? 'unanswered') === 'unanswered') {
                $body['arrivals'][] = ['invitee_id' => $id, 'status' => 'unknown'];
            }
            if ($current['stay'] !== null && !isset($hasStay[$id]) && ($members[$id]['stay'] ?? null) === null) {
                $body['stays'][] = ['invitee_id' => $id, 'choice' => 'undisclosed'];
            }
        }

        return $body;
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
