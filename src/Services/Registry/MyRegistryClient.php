<?php

declare(strict_types=1);

namespace EventsInviteManager\Services\Registry;

if (!defined('ABSPATH')) exit;

/**
 * Read-only MyRegistry MCP client (Streamable HTTP, JSON-RPC 2.0) built on
 * the WordPress HTTP API.
 *
 * One call to fetchGiftList() runs the whole conversation:
 *
 *   1. `initialize` with protocolVersion 2025-11-25, `capabilities: {}`
 *      (encoded as a JSON object) and clientInfo; the negotiated version
 *      must be one this client supports.
 *   2. `notifications/initialized` (a 202 with an empty body is success).
 *   3. `tools/call` → `list_gifts_registry` with `{"registryId": <integer>}`.
 *      The live schema takes camelCase `registryId` as an integer; MyRegistry's
 *      published guide shows `registry_id` as a string, which the live server
 *      does not declare. No filter arguments are sent, so the list is unfiltered.
 *   4. HTTP DELETE of the MCP session, when the server issued one.
 *
 * Every request after initialize carries `MCP-Protocol-Version` and, if the
 * server sent one, `Mcp-Session-Id`. A 404 on a request carrying a session ID
 * means the session expired: the client re-initialises once and retries.
 *
 * Only `result.structuredContent.data` is returned; the human-readable
 * `content` text is never parsed for data, and the tool's UI widget
 * (`_meta["openai/outputTemplate"]`) is never fetched.
 *
 * The endpoint is fixed. TLS verification stays on, redirects are not
 * followed automatically (at most two same-host HTTPS hops are followed by
 * hand), each request has a timeout, the whole conversation has a time budget,
 * and response bodies are size-limited.
 */
class MyRegistryClient
{
    public const ENDPOINT          = 'https://mcp.myregistry.com/mcp/v2';
    public const PROTOCOL_VERSION  = '2025-11-25';
    public const SUPPORTED_VERSIONS = ['2025-11-25', '2025-06-18', '2025-03-26'];
    public const TOOL_LIST_GIFTS   = 'list_gifts_registry';

    /** Largest response body accepted, in bytes. */
    public const MAX_RESPONSE_BYTES = 2 * 1024 * 1024;

    /** Per-request timeout ceiling, in seconds. */
    public const REQUEST_TIMEOUT = 15;

    /** Time budget for one whole fetch, in seconds. */
    public const TOTAL_BUDGET = 40;

    private const MAX_REDIRECTS = 2;

    private McpResponseParser $parser;

    private int $nextId = 1;
    private ?string $sessionId = null;
    private ?string $protocolVersion = null;
    private float $deadline = 0.0;

    /** @var callable(): float */
    private $clock;

    /**
     * @param callable(): float|null $clock Seconds as a float (tests).
     */
    public function __construct(?McpResponseParser $parser = null, ?callable $clock = null)
    {
        $this->parser = $parser ?? new McpResponseParser();
        $this->clock  = $clock ?? static fn(): float => microtime(true);
    }

    /**
     * Reads one registry's complete gift list.
     *
     * @return array<string,mixed> `result.structuredContent.data` as returned by the server.
     * @throws RegistryFetchException
     */
    public function fetchGiftList(int $registryId): array
    {
        if ($registryId <= 0) {
            throw new RegistryFetchException('invalid_registry_id', 'The registry ID must be a positive integer.');
        }

        $this->deadline        = ($this->clock)() + self::TOTAL_BUDGET;
        $this->nextId          = 1;
        $this->sessionId       = null;
        $this->protocolVersion = null;

        try {
            $this->initialize();

            try {
                $result = $this->callTool($registryId);
            } catch (SessionExpired) {
                // One bounded re-initialisation.
                $this->sessionId       = null;
                $this->protocolVersion = null;
                $this->initialize();
                try {
                    $result = $this->callTool($registryId);
                } catch (SessionExpired) {
                    throw new RegistryFetchException('session_expired', 'The registry session expired again after re-initialising.', true);
                }
            }
        } finally {
            $this->closeSession();
        }

        return $this->extractData($result);
    }

    /**
     * Lists the server's tools (diagnostics only; not used during sync).
     *
     * @return array<int, array<string,mixed>>
     * @throws RegistryFetchException
     */
    public function listTools(): array
    {
        $this->deadline = ($this->clock)() + self::TOTAL_BUDGET;
        $this->nextId   = 1;
        $this->sessionId = null;

        try {
            $this->initialize();
            $result = $this->request('tools/list', new \stdClass());
        } finally {
            $this->closeSession();
        }

        return is_array($result['tools'] ?? null) ? $result['tools'] : [];
    }

    // ── Conversation steps ───────────────────────────────────────────────────

    /** @throws RegistryFetchException */
    private function initialize(): void
    {
        $result = $this->request('initialize', [
            'protocolVersion' => self::PROTOCOL_VERSION,
            'capabilities'    => new \stdClass(),
            'clientInfo'      => ['name' => 'events-invite-manager', 'version' => defined('EIM_VERSION') ? EIM_VERSION : '0'],
        ], true);

        $version = $result['protocolVersion'] ?? null;
        if (!is_string($version) || !in_array($version, self::SUPPORTED_VERSIONS, true)) {
            throw new RegistryFetchException('unsupported_protocol', sprintf('The registry server offered an unsupported MCP protocol version (%s).', is_string($version) ? $version : 'none'));
        }

        $this->protocolVersion = $version;
        $this->notify('notifications/initialized');
    }

    /**
     * @return array<string,mixed> The tools/call result.
     * @throws RegistryFetchException|SessionExpired
     */
    private function callTool(int $registryId): array
    {
        return $this->request('tools/call', [
            'name'      => self::TOOL_LIST_GIFTS,
            'arguments' => ['registryId' => $registryId],
        ]);
    }

    /**
     * @param array<string,mixed> $result
     * @return array<string,mixed>
     * @throws RegistryFetchException
     */
    private function extractData(array $result): array
    {
        if (($result['isError'] ?? false) === true) {
            // The text is reported to administrators as diagnostics only.
            $text = '';
            foreach ((array) ($result['content'] ?? []) as $part) {
                if (is_array($part) && ($part['type'] ?? '') === 'text' && is_string($part['text'] ?? null)) {
                    $text .= ' ' . $part['text'];
                }
            }
            throw new RegistryFetchException('tool_error', 'MyRegistry reported an error' . ($text !== '' ? ': ' . trim($text) : '.'));
        }

        $structured = $result['structuredContent'] ?? null;
        if (!is_array($structured) || !is_array($structured['data'] ?? null)) {
            throw new RegistryFetchException('missing_structured_content', 'The registry response had no structured gift data.');
        }

        return $structured['data'];
    }

    // ── JSON-RPC over Streamable HTTP ────────────────────────────────────────

    /**
     * Sends a request and returns its matching result.
     *
     * @param array<string,mixed>|\stdClass $params
     * @return array<string,mixed>
     * @throws RegistryFetchException|SessionExpired
     */
    private function request(string $method, array|\stdClass $params, bool $isInitialize = false): array
    {
        $id       = $this->nextId++;
        $response = $this->post(['jsonrpc' => '2.0', 'id' => $id, 'method' => $method, 'params' => $params]);
        $status   = $response['status'];

        if ($status === 404 && !$isInitialize && $this->sessionId !== null) {
            throw new SessionExpired();
        }

        $this->assertHttpOk($response);

        if ($isInitialize) {
            $session = $response['headers']['mcp-session-id'] ?? '';
            if ($session !== '') {
                if (!preg_match('/^[\x21-\x7E]{1,256}$/', $session)) {
                    throw new RegistryFetchException('invalid_session_id', 'The registry server sent an invalid session ID.');
                }
                $this->sessionId = $session;
            }
        }

        if ($response['body'] === '') {
            throw new RegistryFetchException('empty_response', sprintf('The registry server sent an empty response to %s.', $method), true);
        }

        $messages = $this->parser->parse($response['body'], $response['headers']['content-type'] ?? '');

        foreach ($messages as $message) {
            // Notifications and requests from the server have no matching id;
            // the JSON-RPC id is compared strictly (an SSE event id is separate).
            if (!array_key_exists('id', $message) || $message['id'] !== $id || isset($message['method'])) {
                continue;
            }

            if (isset($message['error'])) {
                $error   = is_array($message['error']) ? $message['error'] : [];
                $code    = isset($error['code']) && is_int($error['code']) ? $error['code'] : 0;
                $text    = is_string($error['message'] ?? null) ? $error['message'] : 'Unknown error.';
                throw new RegistryFetchException('jsonrpc_error', sprintf('MyRegistry returned JSON-RPC error %d: %s', $code, $text), $code === -32603);
            }

            if (!is_array($message['result'] ?? null)) {
                throw new RegistryFetchException('malformed_jsonrpc', 'The registry response had no result object.');
            }

            return $message['result'];
        }

        throw new RegistryFetchException('no_matching_response', sprintf('The registry server did not answer the %s request.', $method), true);
    }

    /** @throws RegistryFetchException */
    private function notify(string $method): void
    {
        $response = $this->post(['jsonrpc' => '2.0', 'method' => $method]);

        // 202 Accepted with an empty body is the expected answer.
        if ($response['status'] < 200 || $response['status'] >= 300) {
            $this->assertHttpOk($response);
        }
    }

    /** Ends the MCP session if the server issued one; failures are ignored. */
    private function closeSession(): void
    {
        if ($this->sessionId === null) {
            return;
        }

        $remaining = $this->remaining();
        if ($remaining >= 1) {
            wp_remote_request(self::ENDPOINT, $this->requestArgs('DELETE', null, min(5, $remaining)));
        }

        $this->sessionId = null;
    }

    /**
     * @param array<string,mixed> $payload
     * @return array{status: int, headers: array<string,string>, body: string}
     * @throws RegistryFetchException
     */
    private function post(array $payload): array
    {
        $remaining = $this->remaining();
        if ($remaining < 1) {
            throw new RegistryFetchException('time_budget_exceeded', 'The registry sync ran out of time.', true);
        }

        $body = wp_json_encode($payload);
        if (!is_string($body)) {
            throw new RegistryFetchException('encode_failed', 'Could not encode the registry request.');
        }

        $url = self::ENDPOINT;

        for ($hop = 0; $hop <= self::MAX_REDIRECTS; $hop++) {
            $raw = wp_remote_post($url, $this->requestArgs('POST', $body, min(self::REQUEST_TIMEOUT, $remaining)));

            if (is_wp_error($raw)) {
                $message = $raw->get_error_message();
                $timeout = stripos($message, 'timed out') !== false || stripos($message, 'timeout') !== false;
                throw new RegistryFetchException($timeout ? 'timeout' : 'transport_error', ($timeout ? 'The registry request timed out: ' : 'The registry request failed: ') . $message, true);
            }

            $status  = (int) wp_remote_retrieve_response_code($raw);
            $headers = $this->headers($raw);
            $content = (string) wp_remote_retrieve_body($raw);

            if (strlen($content) >= self::MAX_RESPONSE_BYTES) {
                throw new RegistryFetchException('response_too_large', 'The registry response exceeded the size limit.');
            }

            if ($status >= 300 && $status < 400) {
                $location = $headers['location'] ?? '';
                $next     = $location !== '' ? \WP_Http::make_absolute_url($location, $url) : '';
                $parts    = $next !== '' ? wp_parse_url($next) : false;
                if (!is_array($parts) || ($parts['scheme'] ?? '') !== 'https' || ($parts['host'] ?? '') !== 'mcp.myregistry.com' || $status === 301 || $status === 302 || $status === 303) {
                    // 301/302/303 may turn POST into GET; never follow them, or any off-host target.
                    throw new RegistryFetchException('unexpected_redirect', sprintf('The registry server redirected the request (HTTP %d).', $status), false, null, $status);
                }
                $url       = $next;
                $remaining = $this->remaining();
                continue;
            }

            return ['status' => $status, 'headers' => $headers, 'body' => $content];
        }

        throw new RegistryFetchException('too_many_redirects', 'The registry server redirected too many times.');
    }

    /** @return array<string,mixed> */
    private function requestArgs(string $method, ?string $body, float $timeout): array
    {
        $headers = [
            'Content-Type' => 'application/json',
            'Accept'       => 'application/json, text/event-stream',
        ];

        if ($this->protocolVersion !== null) {
            $headers['MCP-Protocol-Version'] = $this->protocolVersion;
        }
        if ($this->sessionId !== null) {
            $headers['Mcp-Session-Id'] = $this->sessionId;
        }

        $args = [
            'method'              => $method,
            'headers'             => $headers,
            'timeout'             => max(1, $timeout),
            'redirection'         => 0,
            'sslverify'           => true,
            'limit_response_size' => self::MAX_RESPONSE_BYTES,
            // WordPress's default user agent includes the site URL; send a generic one.
            'user-agent'          => 'EventsInviteManager-RegistrySync/' . (defined('EIM_VERSION') ? EIM_VERSION : '0'),
            'reject_unsafe_urls'  => true,
        ];

        if ($body !== null) {
            $args['body'] = $body;
        }

        return $args;
    }

    /**
     * @param array<string,mixed> $response
     * @throws RegistryFetchException
     */
    private function assertHttpOk(array $response): void
    {
        $status = $response['status'];

        if ($status >= 200 && $status < 300) {
            return;
        }

        $retryAfter = self::parseRetryAfter($response['headers']['retry-after'] ?? '');

        if ($status === 429 || $status === 503) {
            throw new RegistryFetchException('rate_limited', sprintf('MyRegistry asked to slow down (HTTP %d).', $status), true, $retryAfter, $status);
        }
        if ($status === 401 || $status === 403) {
            throw new RegistryFetchException('access_denied', sprintf('MyRegistry refused anonymous access (HTTP %d). The registry may need a visitor password or an API credential.', $status), false, null, $status);
        }
        if ($status >= 500 || $status === 408) {
            throw new RegistryFetchException('http_error', sprintf('MyRegistry returned HTTP %d.', $status), true, $retryAfter, $status);
        }

        throw new RegistryFetchException('http_error', sprintf('MyRegistry returned HTTP %d.', $status), false, null, $status);
    }

    /**
     * Retry-After as delay seconds (integer or HTTP-date), or null.
     */
    public static function parseRetryAfter(string $value): ?int
    {
        $value = trim($value);
        if ($value === '') {
            return null;
        }
        if (ctype_digit($value)) {
            return (int) $value;
        }
        $time = strtotime($value);

        return $time === false ? null : max(0, $time - time());
    }

    /** @return array<string,string> Lower-cased header names. */
    private function headers(array|\ArrayAccess $raw): array
    {
        $out = [];
        foreach (wp_remote_retrieve_headers($raw) as $name => $value) {
            $out[strtolower((string) $name)] = is_array($value) ? (string) end($value) : (string) $value;
        }

        return $out;
    }

    private function remaining(): float
    {
        return $this->deadline - ($this->clock)();
    }
}

