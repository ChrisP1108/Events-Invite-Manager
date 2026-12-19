<?php

declare(strict_types=1);

namespace EventsInviteManager\Admin;

if (!defined('ABSPATH')) exit;

use EventsInviteManager\Models\RequestedInviteeAddOn;
use EventsInviteManager\Services\GuestRequestAnswers;

/**
 * The parts of the additional guest request lists shared by the Requested
 * Add-Ons tab and an event's edit screen: the status badge, who asked, the
 * row's data for the details popup, and the popup itself (driven by the one
 * RiarModal in admin-requested-invitees.js).
 */
trait RendersGuestRequests
{
    private function guestRequestBadge(RequestedInviteeAddOn $request): string
    {
        [$bg, $color] = match ($request->status) {
            RequestedInviteeAddOn::STATUS_APPROVED  => ['#dff0d8', '#3c763d'],
            RequestedInviteeAddOn::STATUS_DENIED    => ['#f2dede', '#a94442'],
            RequestedInviteeAddOn::STATUS_CANCELLED => ['#f0f0f1', '#50575e'],
            default                                 => ['#fcf8e3', '#8a6d3b'],
        };

        return sprintf(
            '<span class="eim-status-badge" style="background:%s;color:%s;padding:2px 8px;border-radius:3px;font-size:12px;white-space:nowrap;">%s</span>',
            esc_attr($bg),
            esc_attr($color),
            esc_html($request->statusLabel())
        );
    }

    /** Admin page of whoever asked: their connection group, or the one person on the invitation. */
    private function guestRequestOwnerUrl(RequestedInviteeAddOn $request): ?string
    {
        if ($request->connectionGroupName !== '') {
            return AdminMenu::tabUrl(AdminMenu::TAB_CONNECTION_GROUPS, ['action' => 'edit', 'id' => $request->connectionGroupId]);
        }

        return $request->primaryInviteeId !== null
            ? AdminMenu::tabUrl(AdminMenu::TAB_INVITEES, ['action' => 'edit', 'id' => $request->primaryInviteeId])
            : null;
    }

    /** The "Requested By" cell's contents. */
    private function guestRequestOwnerLink(RequestedInviteeAddOn $request): string
    {
        $url = $this->guestRequestOwnerUrl($request);

        return $request->requestedBy !== '' && $url !== null
            ? sprintf('<a href="%s">%s</a>', esc_url($url), esc_html($request->requestedBy))
            : '<span style="color:#999;">—</span>';
    }

    /**
     * The row's data-request attribute: everything the details popup shows.
     * The JSON_HEX_* flags matter: esc_attr() leaves entities alone, so a note
     * with "&quot;" in it would otherwise end the JSON string early.
     */
    private function guestRequestData(RequestedInviteeAddOn $request): string
    {
        return (string) wp_json_encode([
            'id'                 => $request->id,
            'firstName'          => $request->firstName,
            'lastName'           => $request->lastName,
            'email'              => $request->email,
            'phone'              => $request->phone,
            'streetAddress'      => $request->streetAddress,
            'city'               => $request->city,
            'state'              => $request->state,
            'zipCode'            => $request->zipCode,
            'imageThumbUrl'      => $request->imageAttachmentId > 0 ? (string) wp_get_attachment_image_url($request->imageAttachmentId, 'thumbnail') : '',
            'imageFullUrl'       => $request->imageAttachmentId > 0 ? (string) wp_get_attachment_image_url($request->imageAttachmentId, 'full') : '',
            'notes'              => $request->notes,
            'answers'            => $request->answers !== [] ? GuestRequestAnswers::summary($request->answers) : [],
            'status'             => $request->status,
            'requestedBy'        => $request->requestedBy,
            'requestedByUrl'     => $this->guestRequestOwnerUrl($request),
            'approvedInviteeUrl' => $request->approvedInviteeId
                ? AdminMenu::tabUrl(AdminMenu::TAB_INVITEES, ['action' => 'edit', 'id' => $request->approvedInviteeId])
                : null,
        ], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
    }

    /** The details/edit/approve/deny popup (hidden; the script fills and shows it). */
    private function renderGuestRequestModal(): void
    {
        ?>
        <div id="eim-riar-modal-overlay" class="eim-modal-overlay" hidden aria-hidden="true">
            <div id="eim-riar-modal"
                 class="eim-modal-dialog"
                 role="dialog"
                 aria-modal="true"
                 tabindex="-1"
                 aria-labelledby="eim-riar-modal-title">

                <div class="eim-modal-header">
                    <h2 id="eim-riar-modal-title" style="margin:0;">Request Details</h2>
                    <button type="button"
                            id="eim-riar-modal-close"
                            class="eim-modal-close button-link"
                            aria-label="Close">&#x2715;</button>
                </div>

                <div class="eim-modal-body">
                    <p style="margin-top:0;">
                        <strong>Requested by:</strong>
                        <a id="eim-riar-owner-link" href="#"></a>
                    </p>

                    <div id="eim-riar-approved-info" style="margin-bottom:16px;display:none;padding:10px 12px;background:#edfaef;border-radius:4px;font-size:13px;">
                        <strong>Approved.</strong> They are on the invitation with the answers below.
                        <a id="eim-riar-invitee-link" href="#">View Invitee</a>
                    </div>

                    <div id="eim-riar-answers" style="margin-bottom:16px;" hidden>
                        <h3 style="margin:0 0 6px;">Their RSVP answers</h3>
                        <table class="widefat striped eim-riar-answers-table"><tbody id="eim-riar-answers-body"></tbody></table>
                        <p class="description eim-riar-answers-help">Saved as this person&rsquo;s RSVP when you approve.</p>
                    </div>

                    <div id="eim-riar-modal-image" style="margin-bottom:16px;display:none;">
                        <a id="eim-riar-modal-img-link" href="#" target="_blank" rel="noopener" title="Open the full-size photo in a new tab">
                            <img id="eim-riar-modal-img" alt="" style="width:80px;height:80px;border-radius:4px;object-fit:cover;vertical-align:top;">
                        </a>
                    </div>

                    <form id="eim-riar-edit-form" novalidate>
                        <input type="hidden" id="eim-riar-edit-id" name="id" value="">

                        <div class="eim-modal-field-grid">
                            <div class="eim-modal-field">
                                <label for="eim-riar-edit-first-name">First Name <span aria-hidden="true" style="color:#d63638;">*</span></label>
                                <input type="text" id="eim-riar-edit-first-name" name="first_name" class="regular-text" maxlength="100" required>
                            </div>
                            <div class="eim-modal-field">
                                <label for="eim-riar-edit-last-name">Last Name <span aria-hidden="true" style="color:#d63638;">*</span></label>
                                <input type="text" id="eim-riar-edit-last-name" name="last_name" class="regular-text" maxlength="100" required>
                            </div>
                            <div class="eim-modal-field">
                                <label for="eim-riar-edit-email">Email</label>
                                <input type="email" id="eim-riar-edit-email" name="email" class="regular-text" maxlength="255">
                            </div>
                            <div class="eim-modal-field">
                                <label for="eim-riar-edit-phone">Phone</label>
                                <input type="text" id="eim-riar-edit-phone" name="phone" class="regular-text" maxlength="40">
                            </div>
                            <div class="eim-modal-field eim-modal-field--full">
                                <label for="eim-riar-edit-street">Street Address</label>
                                <input type="text" id="eim-riar-edit-street" name="street_address" class="regular-text" maxlength="255">
                            </div>
                            <div class="eim-modal-field">
                                <label for="eim-riar-edit-city">City</label>
                                <input type="text" id="eim-riar-edit-city" name="city" class="regular-text" maxlength="100">
                            </div>
                            <div class="eim-modal-field">
                                <label for="eim-riar-edit-state">State</label>
                                <input type="text" id="eim-riar-edit-state" name="state" class="regular-text" maxlength="50">
                            </div>
                            <div class="eim-modal-field">
                                <label for="eim-riar-edit-zip">ZIP Code</label>
                                <input type="text" id="eim-riar-edit-zip" name="zip_code" class="regular-text" maxlength="20">
                            </div>
                            <div class="eim-modal-field eim-modal-field--full">
                                <label for="eim-riar-edit-notes">Note sent with the request</label>
                                <textarea id="eim-riar-edit-notes" name="notes" rows="3" class="large-text"></textarea>
                            </div>
                        </div>
                    </form>
                </div>

                <div class="eim-modal-footer" style="flex-wrap:wrap;gap:8px;">
                    <div id="eim-riar-save-notice" role="status" style="flex-basis:100%;font-size:13px;display:none;"></div>
                    <div class="eim-modal-footer-left">
                        <button type="button" id="eim-riar-save-btn" class="button button-secondary">Save Changes</button>
                    </div>
                    <div class="eim-modal-footer-right">
                        <button type="button" id="eim-riar-deny-btn" class="button" style="margin-right:6px;">Deny</button>
                        <button type="button" id="eim-riar-approve-btn" class="button button-primary">Approve</button>
                    </div>
                </div>
            </div>
        </div>
        <?php
    }
}
