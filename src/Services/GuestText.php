<?php

declare(strict_types=1);

namespace EventsInviteManager\Services;

if (!defined('ABSPATH')) exit;

/**
 * Cleans plain text written by a person (RSVP notes, dietary needs, stay
 * details, messages) without changing what it says.
 *
 * sanitize_textarea_field() is meant for text that may hold HTML: it turns
 * "<3" into "&lt;3", deletes anything that looks like a tag ("<near Heber>")
 * and removes "%de" from "50%de". These fields are plain text, so they're
 * stored as typed and escaped wherever they're shown.
 *
 * Never print the result without escaping it (esc_html(), esc_attr(),
 * textContent): it can contain "<".
 *
 * The theme's RsvpMapper.storedText() mirrors this method to confirm saves;
 * change them together.
 */
final class GuestText
{
    /**
     * Normalises line breaks, drops control characters other than tabs and
     * newlines, and trims.
     */
    public static function clean(mixed $value): string
    {
        if (!is_scalar($value)) {
            return '';
        }

        $text = wp_check_invalid_utf8((string) $value);
        $text = str_replace(["\r\n", "\r"], "\n", $text);
        $text = (string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $text);

        return trim($text);
    }
}
