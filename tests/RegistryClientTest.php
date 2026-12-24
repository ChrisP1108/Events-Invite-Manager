<?php

declare(strict_types=1);

namespace EventsInviteManager\Tests;

use EventsInviteManager\Services\Registry\McpResponseParser;
use EventsInviteManager\Services\Registry\MyRegistryClient;
use EventsInviteManager\Services\Registry\RegistryFetchException;

require_once __DIR__ . '/RegistryTestCase.php';

/**
 * The MCP client against mocked Streamable HTTP responses.
 */
final class RegistryClientTest extends RegistryTestCase
{
    public function testTheConversationFollowsTheProtocol(): void
    {
        $this->queueGiftList();
        $data = (new MyRegistryClient())->fetchGiftList(self::REGISTRY_ID);

        $this->assertSame(7, count($data['gifts']));
        $this->assertSame(3, count($this->httpLog));
        $this->assertNoUnexpectedHttp();

        [$init, $notify, $call] = $this->httpLog;

        foreach ($this->httpLog as $request) {
            $this->assertSame(MyRegistryClient::ENDPOINT, $request['url']);
            $this->assertSame('POST', $request['method']);
            $this->assertSame('application/json, text/event-stream', $request['headers']['Accept']);
            $this->assertSame(true, $request['args']['sslverify']);
            $this->assertSame(0, $request['args']['redirection']);
            $this->assertSame(MyRegistryClient::MAX_RESPONSE_BYTES, $request['args']['limit_response_size']);
            // The default WordPress user agent carries the site URL; ours doesn't.
            $this->assertFalse(str_contains((string) $request['args']['user-agent'], home_url()));
        }

        $this->assertSame('initialize', $init['body']['method']);
        $this->assertSame(1, $init['body']['id']);
        $this->assertSame(MyRegistryClient::PROTOCOL_VERSION, $init['body']['params']['protocolVersion']);
        // capabilities must be a JSON object, never [].
        $raw = json_decode((string) $init['args']['body']);
        $this->assertTrue($raw->params->capabilities instanceof \stdClass);
        $this->assertFalse(isset($init['headers']['MCP-Protocol-Version']));

        $this->assertSame(['jsonrpc' => '2.0', 'method' => 'notifications/initialized'], $notify['body']);
        $this->assertSame(MyRegistryClient::PROTOCOL_VERSION, $notify['headers']['MCP-Protocol-Version']);

        $this->assertSame('tools/call', $call['body']['method']);
        $this->assertSame('list_gifts_registry', $call['body']['params']['name']);
        // An integer, and nothing else: no filters, no visitor password, no write tools.
        $this->assertSame(['registryId' => self::REGISTRY_ID], $call['body']['params']['arguments']);
        $this->assertTrue(is_int($call['body']['params']['arguments']['registryId']));
        $this->assertFalse(isset($call['headers']['Mcp-Session-Id']));
    }

    public function testASessionIdIsSentBackAndTheSessionClosed(): void
    {
        $this->queueGiftList(null, ['session' => 'abc-123']);
        (new MyRegistryClient())->fetchGiftList(self::REGISTRY_ID);

        $this->assertSame(4, count($this->httpLog));
        $this->assertSame('abc-123', $this->httpLog[1]['headers']['Mcp-Session-Id']);
        $this->assertSame('abc-123', $this->httpLog[2]['headers']['Mcp-Session-Id']);
        $this->assertSame('DELETE', $this->httpLog[3]['method']);
        $this->assertNoUnexpectedHttp();
    }

    public function testAnExpiredSessionIsReinitialisedOnce(): void
    {
        // Request IDs keep counting across the re-initialisation: 1, 2, then 3, 4.
        $init = fn(string $session, int $id = 1) => $this->sse(['jsonrpc' => '2.0', 'id' => $id, 'result' => $this->initializeResult()], 200, ['Mcp-Session-Id' => $session]);
        $this->httpQueue = [
            $init('first'), $this->accepted(), $this->response(404, '', []),
            $init('second', 3), $this->accepted(), $this->sse(['jsonrpc' => '2.0', 'id' => 4, 'result' => $this->toolResult($this->fixtureData())]),
            $this->response(200, '', []),
        ];

        $data = (new MyRegistryClient())->fetchGiftList(self::REGISTRY_ID);

        $this->assertSame(7, count($data['gifts']));
        $this->assertSame('second', $this->httpLog[5]['headers']['Mcp-Session-Id']);
        $this->assertNoUnexpectedHttp();

        // A second expiry is not retried again.
        $this->httpLog   = [];
        $this->httpQueue = [
            $init('a'), $this->accepted(), $this->response(404, '', []),
            $init('b', 3), $this->accepted(), $this->response(404, '', []),
            $this->response(200, '', []),
        ];
        $this->assertFetchFails('session_expired', true);
        $this->assertSame(7, count($this->httpLog));
    }

    public function testPlainJsonResponsesWork(): void
    {
        $this->httpQueue = [
            $this->json(['jsonrpc' => '2.0', 'id' => 1, 'result' => $this->initializeResult()]),
            $this->accepted(),
            $this->json(['jsonrpc' => '2.0', 'id' => 2, 'result' => $this->toolResult($this->fixtureData())]),
        ];

        $this->assertSame(7, count((new MyRegistryClient())->fetchGiftList(self::REGISTRY_ID)['gifts']));
    }

    public function testResponsesAreMatchedById(): void
    {
        // A server notification and a stale answer arrive first in the stream.
        $this->httpQueue = [
            $this->sse(['jsonrpc' => '2.0', 'id' => 1, 'result' => $this->initializeResult()]),
            $this->accepted(),
            $this->sse(
                ['jsonrpc' => '2.0', 'method' => 'notifications/progress', 'params' => []],
                200,
                [],
                [
                    ['jsonrpc' => '2.0', 'id' => '2', 'result' => $this->toolResult(['gifts' => []])],
                    ['jsonrpc' => '2.0', 'id' => 99, 'result' => $this->toolResult(['gifts' => []])],
                    ['jsonrpc' => '2.0', 'id' => 2, 'result' => $this->toolResult($this->fixtureData())],
                ]
            ),
        ];

        $this->assertSame(7, count((new MyRegistryClient())->fetchGiftList(self::REGISTRY_ID)['gifts']));

        $this->httpQueue = [
            $this->sse(['jsonrpc' => '2.0', 'id' => 1, 'result' => $this->initializeResult()]),
            $this->accepted(),
            $this->sse(['jsonrpc' => '2.0', 'id' => 3, 'result' => $this->toolResult($this->fixtureData())]),
        ];
        $this->assertFetchFails('no_matching_response', true);
    }

    public function testVersionNegotiation(): void
    {
        $this->queueGiftList(null, ['version' => '2025-06-18']);
        (new MyRegistryClient())->fetchGiftList(self::REGISTRY_ID);
        $this->assertSame('2025-06-18', $this->httpLog[2]['headers']['MCP-Protocol-Version']);

        $this->httpQueue = [$this->sse(['jsonrpc' => '2.0', 'id' => 1, 'result' => $this->initializeResult('2099-01-01')])];
        $this->assertFetchFails('unsupported_protocol', false);
    }

    public function testFailuresAreClassified(): void
    {
        $cases = [
            'transport'    => [[new \WP_Error('http_request_failed', 'cURL error 6: Could not resolve host')], 'transport_error', true],
            'timeout'      => [[new \WP_Error('http_request_failed', 'cURL error 28: Operation timed out after 15000 milliseconds')], 'timeout', true],
            'rate limited' => [[$this->response(429, 'slow down', ['Retry-After' => '120'])], 'rate_limited', true],
            'unavailable'  => [[$this->response(503, '', [])], 'rate_limited', true],
            'denied'       => [[$this->response(403, '', [])], 'access_denied', false],
            'server error' => [[$this->response(500, '', [])], 'http_error', true],
            'bad request'  => [[$this->response(400, '', [])], 'http_error', false],
            'not accepted' => [[$this->response(406, 'Client must accept both application/json and text/event-stream', [])], 'http_error', false],
            'html'         => [[$this->response(200, '<html></html>', ['Content-Type' => 'text/html'])], 'unexpected_content_type', false],
            'bad json'     => [[$this->response(200, '{"jsonrpc":', ['Content-Type' => 'application/json'])], 'malformed_json', true],
            'empty'        => [[$this->response(200, '', ['Content-Type' => 'text/event-stream'])], 'empty_response', true],
            'rpc error'    => [[$this->sse(['jsonrpc' => '2.0', 'id' => 1, 'error' => ['code' => -32601, 'message' => 'Method not found']])], 'jsonrpc_error', false],
            'internal'     => [[$this->sse(['jsonrpc' => '2.0', 'id' => 1, 'error' => ['code' => -32603, 'message' => 'Internal error']])], 'jsonrpc_error', true],
            'too large'    => [[$this->response(200, str_repeat('x', MyRegistryClient::MAX_RESPONSE_BYTES), ['Content-Type' => 'text/event-stream'])], 'response_too_large', false],
            'bad session'  => [[$this->sse(['jsonrpc' => '2.0', 'id' => 1, 'result' => $this->initializeResult()], 200, ['Mcp-Session-Id' => "bad id\x01"])], 'invalid_session_id', false],
            'redirect off' => [[$this->response(307, '', ['Location' => 'https://evil.example/mcp'])], 'unexpected_redirect', false],
            'redirect 302' => [[$this->response(302, '', ['Location' => 'https://mcp.myregistry.com/other'])], 'unexpected_redirect', false],
        ];

        foreach ($cases as $label => [$queue, $code, $transient]) {
            $this->httpQueue = $queue;
            $this->assertFetchFails($code, $transient, $label);
        }

        $this->httpQueue = [$this->response(429, '', ['Retry-After' => '120'])];
        try {
            (new MyRegistryClient())->fetchGiftList(self::REGISTRY_ID);
        } catch (RegistryFetchException $e) {
            $this->assertSame(120, $e->retryAfter);
        }
        $this->assertNoUnexpectedHttp();
    }

    public function testAToolErrorOrMissingDataIsAFailure(): void
    {
        $tool = function (array $result): void {
            $this->httpQueue = [
                $this->sse(['jsonrpc' => '2.0', 'id' => 1, 'result' => $this->initializeResult()]),
                $this->accepted(),
                $this->sse(['jsonrpc' => '2.0', 'id' => 2, 'result' => $result]),
            ];
        };

        $tool(['content' => [['type' => 'text', 'text' => 'Registry not found']], 'isError' => true]);
        $this->assertFetchFails('tool_error', false);

        // The text content is never read as data.
        $tool(['content' => [['type' => 'text', 'text' => '{"gifts":[]}']], 'isError' => false]);
        $this->assertFetchFails('missing_structured_content', false);
    }

    public function testSameHostTemporaryRedirectsAreFollowedWithPost(): void
    {
        $this->httpQueue = [
            $this->response(307, '', ['Location' => '/mcp/v3']),
            $this->sse(['jsonrpc' => '2.0', 'id' => 1, 'result' => $this->initializeResult()]),
            $this->accepted(),
            $this->sse(['jsonrpc' => '2.0', 'id' => 2, 'result' => $this->toolResult($this->fixtureData())]),
        ];

        (new MyRegistryClient())->fetchGiftList(self::REGISTRY_ID);
        $this->assertSame('https://mcp.myregistry.com/mcp/v3', $this->httpLog[1]['url']);
        $this->assertSame('POST', $this->httpLog[1]['method']);
    }

    public function testTheTotalTimeBudgetIsEnforcedWithoutSleeping(): void
    {
        $time   = 1000.0;
        $client = new MyRegistryClient(null, function () use (&$time): float {
            return $time;
        });
        $this->httpQueue = [
            function () use (&$time) {
                $time += MyRegistryClient::TOTAL_BUDGET; // the first request used everything

                return $this->sse(['jsonrpc' => '2.0', 'id' => 1, 'result' => $this->initializeResult()]);
            },
        ];

        try {
            $client->fetchGiftList(self::REGISTRY_ID);
            throw new AssertionFailed('expected time_budget_exceeded');
        } catch (RegistryFetchException $e) {
            $this->assertSame('time_budget_exceeded', $e->errorCode);
        }
        $this->assertSame(1, count($this->httpLog));
    }

    public function testInvalidRegistryIdsAreRefusedBeforeAnyRequest(): void
    {
        $this->assertFetchFails('invalid_registry_id', false, 'zero', 0);
        $this->assertSame([], $this->httpLog);
    }

    public function testErrorMessagesAreBoundedPlainText(): void
    {
        $e = new RegistryFetchException('x', "line one\nline two <b>" . str_repeat('y', 1000));

        $this->assertTrue(mb_strlen($e->getMessage()) <= RegistryFetchException::MAX_MESSAGE);
        $this->assertFalse(str_contains($e->getMessage(), "\n"));
        $this->assertFalse(str_contains($e->getMessage(), '<b>'));
    }

    public function testRetryAfterParsing(): void
    {
        $this->assertSame(30, MyRegistryClient::parseRetryAfter('30'));
        $this->assertSame(null, MyRegistryClient::parseRetryAfter(''));
        $this->assertSame(null, MyRegistryClient::parseRetryAfter('soon'));
        $date = gmdate('D, d M Y H:i:s', time() + 90) . ' GMT';
        $parsed = MyRegistryClient::parseRetryAfter($date);
        $this->assertTrue($parsed !== null && $parsed >= 85 && $parsed <= 91, (string) $parsed);
    }

    public function testSseParsing(): void
    {
        $parser = new McpResponseParser();
        $body   = ": keep-alive comment\r\n"
            . "id: 7\r\n"
            . "event: message\r\n"
            . "data: {\"jsonrpc\":\"2.0\",\r\n"
            . "data:\"id\":1,\"result\":{\"a\":1}}\r\n"
            . "\r\n"
            . "event: ping\n"
            . "data: {\"jsonrpc\":\"2.0\",\"method\":\"ignored\"}\n"
            . "\n"
            . "data: {\"jsonrpc\":\"2.0\",\"id\":2,\"result\":{}}"; // last event without a trailing blank line

        $messages = $parser->parse($body, 'text/event-stream; charset=utf-8');

        $this->assertSame(2, count($messages));
        $this->assertSame(['a' => 1], $messages[0]['result']);
        $this->assertSame(2, $messages[1]['id']);

        // A batch in plain JSON.
        $batch = $parser->parse('[{"jsonrpc":"2.0","id":1,"result":{}},{"jsonrpc":"2.0","method":"x"}]', 'application/json');
        $this->assertSame(2, count($batch));

        try {
            $parser->parse('{"id":1,"result":{}}', 'application/json');
            throw new AssertionFailed('expected malformed_jsonrpc');
        } catch (RegistryFetchException $e) {
            $this->assertSame('malformed_jsonrpc', $e->errorCode);
        }
    }

    private function assertFetchFails(string $code, bool $transient, string $label = '', int $registryId = self::REGISTRY_ID): void
    {
        try {
            (new MyRegistryClient())->fetchGiftList($registryId);
        } catch (RegistryFetchException $e) {
            $this->assertSame($code, $e->errorCode, $label . ' code (' . $e->getMessage() . ')');
            $this->assertSame($transient, $e->transient, $label . ' transient');
            $this->httpQueue = [];

            return;
        }

        throw new AssertionFailed("{$label}: expected {$code}, but the fetch succeeded");
    }
}
