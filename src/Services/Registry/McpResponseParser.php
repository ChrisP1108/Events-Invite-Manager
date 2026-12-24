<?php

declare(strict_types=1);

namespace EventsInviteManager\Services\Registry;

if (!defined('ABSPATH')) exit;

/**
 * Turns a Streamable HTTP response body into JSON-RPC messages.
 *
 * The server may answer a POST with plain JSON (`application/json`) or with a
 * Server-Sent Events stream (`text/event-stream`). SSE is parsed per the HTML
 * living standard: CRLF, CR and LF line endings; `:` comment lines; one
 * optional space after the field colon; multi-line `data` joined with "\n";
 * events dispatched at blank lines. Only events of type `message` (or no
 * type) carry JSON-RPC. The SSE `id:` field is the stream's resumption
 * cursor and is unrelated to the JSON-RPC `id`, so it is read and ignored.
 *
 * A trailing event without its closing blank line is still dispatched; a
 * body cut off mid-message then fails JSON decoding instead of being used.
 */
final class McpResponseParser
{
    /** Maximum JSON nesting accepted. */
    private const JSON_DEPTH = 64;

    /**
     * @return array<int, array<string,mixed>> JSON-RPC message objects, in stream order.
     * @throws RegistryFetchException When the body is not valid JSON-RPC content.
     */
    public function parse(string $body, string $contentType): array
    {
        $mime = strtolower(trim(explode(';', $contentType)[0]));

        if ($mime === 'text/event-stream') {
            $messages = [];
            foreach ($this->sseEvents($body) as $event) {
                if ($event['event'] !== '' && $event['event'] !== 'message') {
                    continue;
                }
                if (trim($event['data']) === '') {
                    continue;
                }
                array_push($messages, ...$this->decodeMessages($event['data']));
            }

            return $messages;
        }

        if ($mime === 'application/json' || str_ends_with($mime, '+json')) {
            return $this->decodeMessages($body);
        }

        throw new RegistryFetchException('unexpected_content_type', sprintf('Unexpected response content type "%s".', $mime === '' ? 'none' : $mime));
    }

    /**
     * Splits an SSE stream into events.
     *
     * @return array<int, array{event: string, data: string, id: ?string}>
     */
    public function sseEvents(string $body): array
    {
        $body   = str_replace(["\r\n", "\r"], "\n", $body);
        $lines  = explode("\n", $body);
        $events = [];
        $data   = [];
        $type   = '';
        $id     = null;
        $hasData = false;

        $dispatch = static function () use (&$events, &$data, &$type, &$id, &$hasData): void {
            if ($hasData) {
                $events[] = ['event' => $type, 'data' => implode("\n", $data), 'id' => $id];
            }
            $data    = [];
            $type    = '';
            $hasData = false;
        };

        foreach ($lines as $line) {
            if ($line === '') {
                $dispatch();
                continue;
            }

            if ($line[0] === ':') {
                continue; // comment / keep-alive
            }

            $colon = strpos($line, ':');
            $field = $colon === false ? $line : substr($line, 0, $colon);
            $value = $colon === false ? '' : substr($line, $colon + 1);
            if (str_starts_with($value, ' ')) {
                $value = substr($value, 1);
            }

            switch ($field) {
                case 'data':
                    $data[]  = $value;
                    $hasData = true;
                    break;
                case 'event':
                    $type = $value;
                    break;
                case 'id':
                    if (!str_contains($value, "\0")) {
                        $id = $value;
                    }
                    break;
                default:
                    break; // retry and unknown fields
            }
        }

        $dispatch();

        return $events;
    }

    /**
     * @return array<int, array<string,mixed>>
     * @throws RegistryFetchException
     */
    private function decodeMessages(string $json): array
    {
        try {
            $decoded = json_decode($json, true, self::JSON_DEPTH, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new RegistryFetchException('malformed_json', 'The registry response was not valid JSON (it may have been truncated).', true);
        }

        if (!is_array($decoded)) {
            throw new RegistryFetchException('malformed_jsonrpc', 'The registry response was not a JSON-RPC message.');
        }

        // A batch is a JSON array of message objects.
        $list = array_is_list($decoded) && $decoded !== [] ? $decoded : [$decoded];

        foreach ($list as $message) {
            if (!is_array($message) || ($message['jsonrpc'] ?? null) !== '2.0') {
                throw new RegistryFetchException('malformed_jsonrpc', 'The registry response contained a message that is not JSON-RPC 2.0.');
            }
        }

        return array_values($list);
    }
}
