<?php

declare(strict_types=1);

namespace EventsInviteManager\Services;

if (!defined('ABSPATH')) exit;

use EventsInviteManager\Database\DatabaseManager;

/**
 * The optional photo sent with an additional guest request.
 *
 * Guests have no account, so nothing they send is kept as it arrived: the
 * photo travels inside the request as a base64 data URL, and only its pixels
 * are used, redrawn as a new JPEG. That drops hidden data (such as where it
 * was taken) and anything that isn't a picture.
 *
 * It is stored in the Media Library as a *private* attachment with a random
 * file name, so it isn't listed by the public media endpoint. The request,
 * and the invitee once approved, refer to it by attachment ID.
 */
final class GuestRequestPhoto
{
    /** Size of the picture as sent, before base64. */
    public const MAX_BYTES = 3 * 1024 * 1024;

    private const MAX_PIXELS = 16000000; // what can be opened without running out of memory
    private const MAX_EDGE   = 1200;
    private const QUALITY    = 85;

    /** Marks attachments that came from a guest, so only those are ever deleted here. */
    private const META = '_eim_guest_request_photo';

    /** Whether this server can redraw a photo; without that none are accepted. */
    public static function isAvailable(): bool
    {
        return function_exists('imagecreatefromstring') && function_exists('imagejpeg');
    }

    /**
     * Turns what was sent into a clean JPEG.
     *
     * @param mixed $value A `data:image/…;base64,…` URL, or nothing.
     * @return array{jpeg: string, error: string} Both empty when no photo was sent.
     */
    public static function read(mixed $value): array
    {
        $fail = static fn(string $message): array => ['jpeg' => '', 'error' => $message];

        if ($value === null || $value === '') {
            return $fail('');
        }
        if (!self::isAvailable()) {
            return $fail('Photos can\'t be added right now. Please send your request without one.');
        }
        if (!is_string($value) || preg_match('#^data:image/(?:jpeg|png|webp);base64,#', substr($value, 0, 40), $prefix) !== 1) {
            return $fail('Choose a JPG, PNG or WebP photo.');
        }
        if (strlen($value) > self::MAX_BYTES * 4 / 3 + 100) {
            return $fail('This photo is too large. Please choose a smaller one.');
        }

        $bytes = base64_decode(substr($value, strlen($prefix[0])), true);
        $info  = $bytes !== false && $bytes !== '' ? @getimagesizefromstring($bytes) : false;

        if ($info === false || !in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP], true)) {
            return $fail('We couldn\'t read this photo. Please choose a different one.');
        }
        if ($info[0] * $info[1] > self::MAX_PIXELS) {
            return $fail('This photo is too large. Please choose a smaller one.');
        }

        wp_raise_memory_limit('image');
        $jpeg = self::redraw($bytes);

        return $jpeg !== '' ? ['jpeg' => $jpeg, 'error' => ''] : $fail('We couldn\'t read this photo. Please choose a different one.');
    }

    /** @return string JPEG data, or '' when the picture can't be opened. */
    private static function redraw(string $bytes): string
    {
        $source = @imagecreatefromstring($bytes);
        if ($source === false) {
            return '';
        }

        $width  = imagesx($source);
        $height = imagesy($source);
        $scale  = min(1, self::MAX_EDGE / max($width, $height));
        $toW    = max(1, (int) round($width * $scale));
        $toH    = max(1, (int) round($height * $scale));
        $target = imagecreatetruecolor($toW, $toH);

        // JPEG has no transparency: what was see-through becomes white.
        imagefill($target, 0, 0, (int) imagecolorallocate($target, 255, 255, 255));
        imagecopyresampled($target, $source, 0, 0, 0, 0, $toW, $toH, $width, $height);

        ob_start();
        $ok   = imagejpeg($target, null, self::QUALITY);
        $jpeg = (string) ob_get_clean();

        return $ok ? $jpeg : '';
    }

    /**
     * Adds the photo to the Media Library.
     *
     * @param string $jpeg From read().
     * @param string $name The guest's name: the attachment's title and alt text.
     * @return int Attachment ID, or 0 when it couldn't be stored.
     */
    public static function store(string $jpeg, string $name): int
    {
        require_once ABSPATH . 'wp-admin/includes/image.php';

        $file = wp_upload_bits('guest-photo-' . strtolower(wp_generate_password(24, false)) . '.jpg', null, $jpeg);
        if (!empty($file['error'])) {
            return 0;
        }

        $id = wp_insert_attachment(wp_slash([
            'post_mime_type' => 'image/jpeg',
            'post_title'     => $name,
            'post_status'    => 'private',
        ]), $file['file'], 0, true);

        if (is_wp_error($id) || $id === 0) {
            wp_delete_file($file['file']);
            return 0;
        }

        update_post_meta($id, self::META, 1);
        update_post_meta($id, '_wp_attachment_image_alt', wp_slash($name));
        wp_update_attachment_metadata($id, wp_generate_attachment_metadata($id, $file['file']));

        return $id;
    }

    /**
     * Deletes a guest's photo that nothing uses any more. Photos picked by an
     * admin, and ones an invitee or another request still has, are left alone.
     */
    public static function deleteIfUnused(int $attachmentId): void
    {
        global $wpdb;

        if ($attachmentId <= 0 || !get_post_meta($attachmentId, self::META, true)) {
            return;
        }

        foreach ([DatabaseManager::inviteesTable(), DatabaseManager::requestedInviteeAddOnsTable()] as $table) {
            if ((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$table} WHERE image_attachment_id = %d", $attachmentId)) > 0) {
                return;
            }
        }

        wp_delete_attachment($attachmentId, true);
    }
}
