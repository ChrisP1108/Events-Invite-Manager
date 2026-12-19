<?php

declare(strict_types=1);

namespace EventsInviteManager\Services;

if (!defined('ABSPATH')) exit;

/**
 * Writes standard (RFC 4180) CSV rows.
 *
 * PHP's fputcsv() treats a backslash as an escape character by default, which
 * spreadsheets don't: text containing \" then runs into the next column.
 */
final class CsvWriter
{
    /**
     * @param resource $stream
     * @param array<int, scalar|null> $fields
     */
    public static function row($stream, array $fields): void
    {
        fputcsv($stream, $fields, ',', '"', '');
    }
}
