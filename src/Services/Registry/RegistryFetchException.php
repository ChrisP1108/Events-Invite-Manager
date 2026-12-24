<?php

declare(strict_types=1);

namespace EventsInviteManager\Services\Registry;

if (!defined('ABSPATH')) exit;

/**
 * A failed MyRegistry read: transport, HTTP, JSON-RPC, tool or validation.
 *
 * `$errorCode` is a short machine-readable slug shown to administrators
 * (never to guests). `$transient` decides whether the sync is retried with
 * backoff; `$retryAfter` carries a server Retry-After in seconds.
 */
final class RegistryFetchException extends \RuntimeException
{
    /** Longest message kept for administrator diagnostics. */
    public const MAX_MESSAGE = 300;

    public function __construct(
        public readonly string $errorCode,
        string $message,
        public readonly bool $transient = false,
        public readonly ?int $retryAfter = null,
        public readonly ?int $httpStatus = null
    ) {
        parent::__construct(self::bound($message));
    }

    /** Plain, single-line text of at most MAX_MESSAGE characters. */
    public static function bound(string $message): string
    {
        $message = trim((string) preg_replace('/\s+/u', ' ', wp_strip_all_tags($message)));

        return mb_strlen($message) > self::MAX_MESSAGE ? mb_substr($message, 0, self::MAX_MESSAGE - 1) . '…' : $message;
    }
}
