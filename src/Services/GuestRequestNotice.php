<?php

declare(strict_types=1);

namespace EventsInviteManager\Services;

if (!defined('ABSPATH')) exit;

use EventsInviteManager\Admin\AdminMenu;
use EventsInviteManager\Models\RequestedInviteeAddOn;

/**
 * The email telling the hosts that an additional guest was requested.
 *
 * Sent to the addresses saved on the Requested Add-Ons tab, or to the site's
 * administration email when none are. Plain text, so nothing a guest typed is
 * ever read as HTML.
 */
final class GuestRequestNotice
{
    public const OPTION_EMAILS = 'eim_guest_request_notice_email';

    /** @return bool Whether wp_mail() accepted the message. */
    public static function send(RequestedInviteeAddOn $request, RsvpBundle $bundle): bool
    {
        $recipients = self::recipients();

        if ($recipients === []) {
            return false;
        }

        $names = array_values(array_filter(array_map(static fn($m): string => trim($m->firstName . ' ' . $m->lastName), $bundle->members())));
        $last  = array_pop($names);
        $lines = [
            sprintf('%s asked to bring an additional guest: %s.', $names !== [] ? implode(', ', $names) . ' and ' . $last : $last, $request->fullName()),
            '',
        ];

        foreach (GuestRequestAnswers::summary($request->answers) as $row) {
            $lines[] = $row['label'] . ': ' . $row['value'];
        }
        foreach (['Email' => $request->email, 'Phone' => $request->phone, 'Address' => $request->addressLine()] as $label => $value) {
            if ($value !== '') {
                $lines[] = $label . ': ' . $value;
            }
        }
        if ($request->imageAttachmentId > 0) {
            $lines[] = 'Photo: sent with the request';
        }
        if ($request->notes !== '') {
            $lines[] = '';
            $lines[] = 'Their note: ' . $request->notes;
        }

        $lines[] = '';
        $lines[] = 'Approve or deny it here:';
        $lines[] = AdminMenu::tabUrl(AdminMenu::TAB_REQUESTED_INVITEES);

        return wp_mail(
            $recipients,
            sprintf('Additional guest requested: %s', $request->fullName()),
            implode("\n", $lines)
        );
    }

    /** @return string[] */
    public static function recipients(): array
    {
        $saved = self::parse((string) get_option(self::OPTION_EMAILS, ''))['valid'];

        if ($saved !== []) {
            return $saved;
        }

        $admin = (string) get_option('admin_email', '');

        return is_email($admin) ? [$admin] : [];
    }

    /**
     * Splits a comma-separated list into valid and unusable addresses.
     *
     * @return array{valid: string[], invalid: string[]}
     */
    public static function parse(string $list): array
    {
        $result = ['valid' => [], 'invalid' => []];

        foreach (array_unique(array_filter(array_map('trim', preg_split('/[,;\s]+/', $list) ?: []))) as $email) {
            $result[is_email($email) ? 'valid' : 'invalid'][] = $email;
        }

        return $result;
    }
}
