<?php

declare(strict_types=1);

namespace EventsInviteManager\Admin\Pages\EventsManager\SubPages;

if (!defined('ABSPATH')) exit;

use EventsInviteManager\Admin\AbstractAdminPage;
use EventsInviteManager\Admin\AdminMenu;
use EventsInviteManager\Admin\RendersGuestRequests;
use EventsInviteManager\Models\RequestedInviteeAddOn;
use EventsInviteManager\Services\GuestRequestNotice;

/**
 * Manages the Requested Invitee Add-Ons list: additional guests asked for on
 * the guest dashboard, with their RSVP answers, waiting to be approved or denied.
 */
final class RequestedInviteesPage extends AbstractAdminPage
{
    use RendersGuestRequests;

    /**
     * Dispatches non-AJAX form actions for this tab.
     *
     * @param string $action
     * @return void
     */
    public function handleAction(string $action): void
    {
        match ($action) {
            'delete_riar'       => $this->handleDelete(),
            'bulk_delete_riars' => $this->handleBulkDelete(),
            'save_riar_notice'  => $this->handleSaveNotice(),
            default             => null,
        };
    }

    // -------------------------------------------------------------------------
    // AJAX handlers
    // -------------------------------------------------------------------------

    /**
     * Handles wp_ajax_eim_search_requested_invitees.
     *
     * Returns paginated, filtered, sorted table rows for the live-search UI.
     *
     * @return void
     */
    public function handleAjaxSearch(): void
    {
        check_ajax_referer('eim_search_requested_invitees_nonce', 'nonce');

        if (!current_user_can('manage_options')) {
            wp_send_json_error('Insufficient permissions.', 403);
        }

        $query   = sanitize_text_field(wp_unslash($_GET['query'] ?? ''));
        $sort    = $this->sanitizeSortKey((string) ($_GET['sort'] ?? 'created_at'));
        $order   = $this->sanitizeSortOrder((string) ($_GET['order'] ?? 'desc'));
        $field   = $this->sanitizeFieldKey((string) ($_GET['field'] ?? ''));
        $page    = max(1, (int) ($_GET['page']     ?? 1));
        $perPage = $this->perPageParam();

        $all   = RequestedInviteeAddOn::listForAdmin($query, $sort, $order, $field);
        $total = count($all);
        $paged = array_slice($all, ($page - 1) * $perPage, $perPage);

        ob_start();
        $this->renderRows($paged, $query, ($page - 1) * $perPage);
        $html = (string) ob_get_clean();

        wp_send_json_success(['html' => $html, 'count' => $total, 'total' => $total]);
    }

    /**
     * Handles wp_ajax_eim_approve_invitee_request.
     *
     * Approves a request: the person joins the invitation with their answers saved
     * as their RSVP. Returns the updated status badge HTML, or a message saying why
     * nothing was changed.
     *
     * @return void
     */
    public function handleAjaxApprove(): void
    {
        check_ajax_referer('eim_approve_invitee_request_nonce', 'nonce');

        if (!current_user_can('manage_options')) {
            wp_send_json_error('Insufficient permissions.', 403);
        }

        $id     = (int) ($_POST['id'] ?? 0);
        $result = RequestedInviteeAddOn::approve($id);

        if (!$result['success']) {
            wp_send_json_error([
                'code'    => $result['error'] ?? 'unknown_error',
                'message' => $this->approvalErrorMessage($result['error'] ?? '', $result['message'] ?? ''),
            ]);
        }

        $inviteeUrl = AdminMenu::tabUrl(AdminMenu::TAB_INVITEES, [
            'action' => 'edit',
            'id'     => $result['invitee_id'],
        ]);

        wp_send_json_success([
            'status'      => 'approved',
            'invitee_id'  => $result['invitee_id'],
            'invitee_url' => $inviteeUrl,
            'badge_html'  => $this->guestRequestBadge(RequestedInviteeAddOn::find($id)),
        ]);
    }

    /**
     * Handles wp_ajax_eim_deny_invitee_request.
     *
     * Marks the request as denied; it remains visible for future admin review.
     *
     * @return void
     */
    public function handleAjaxDeny(): void
    {
        check_ajax_referer('eim_deny_invitee_request_nonce', 'nonce');

        if (!current_user_can('manage_options')) {
            wp_send_json_error('Insufficient permissions.', 403);
        }

        $id = (int) ($_POST['id'] ?? 0);

        if (!RequestedInviteeAddOn::deny($id)) {
            wp_send_json_error(['code' => 'already_reviewed', 'message' => $this->approvalErrorMessage('already_reviewed')]);
        }

        wp_send_json_success([
            'status'     => 'denied',
            'badge_html' => $this->guestRequestBadge(RequestedInviteeAddOn::find($id)),
        ]);
    }

    /**
     * Handles wp_ajax_eim_update_invitee_request.
     *
     * Saves admin edits to the request's personal info fields (typo corrections etc.)
     *
     * @return void
     */
    public function handleAjaxUpdate(): void
    {
        check_ajax_referer('eim_update_invitee_request_nonce', 'nonce');

        if (!current_user_can('manage_options')) {
            wp_send_json_error('Insufficient permissions.', 403);
        }

        $id    = (int) ($_POST['id'] ?? 0);
        $email = trim((string) wp_unslash($_POST['email'] ?? ''));

        $data = [
            'first_name'     => sanitize_text_field(wp_unslash($_POST['first_name'] ?? '')),
            'last_name'      => sanitize_text_field(wp_unslash($_POST['last_name'] ?? '')),
            'email'          => sanitize_email($email),
            'phone'          => sanitize_text_field(wp_unslash($_POST['phone'] ?? '')),
            'street_address' => sanitize_text_field(wp_unslash($_POST['street_address'] ?? '')),
            'city'           => sanitize_text_field(wp_unslash($_POST['city'] ?? '')),
            'state'          => sanitize_text_field(wp_unslash($_POST['state'] ?? '')),
            'zip_code'       => sanitize_text_field(wp_unslash($_POST['zip_code'] ?? '')),
            'notes'          => sanitize_textarea_field(wp_unslash($_POST['notes'] ?? '')),
        ];

        if ($data['first_name'] === '' || $data['last_name'] === '') {
            wp_send_json_error(['code' => 'required_fields', 'message' => 'A first and last name are required.']);
        }

        if ($email !== '' && !is_email($email)) {
            wp_send_json_error(['code' => 'invalid_email', 'message' => 'Enter a valid email address, or leave it blank.']);
        }

        if (!RequestedInviteeAddOn::update($id, $data)) {
            wp_send_json_error(['code' => 'update_failed', 'message' => 'Could not save the changes. Please try again.']);
        }

        wp_send_json_success(['data' => $data]);
    }

    // -------------------------------------------------------------------------
    // Page rendering
    // -------------------------------------------------------------------------

    /**
     * Renders the Requested Invitee Add-Ons page (list only — no add/edit form).
     *
     * @return void
     */
    public function renderPage(): void
    {
        RequestedInviteeAddOn::maybeCreateTable();
        $this->renderList();
    }

    // -------------------------------------------------------------------------
    // Private rendering helpers
    // -------------------------------------------------------------------------

    private function renderList(): void
    {
        $message = (string) ($_GET['eim_message'] ?? '');
        $error   = (string) ($_GET['eim_error']   ?? '');
        $search  = sanitize_text_field(wp_unslash($_GET['s'] ?? ''));
        $sort    = $this->sanitizeSortKey((string) ($_GET['sort']  ?? 'created_at'));
        $order   = $this->sanitizeSortOrder((string) ($_GET['order'] ?? 'desc'));
        $field   = $this->sanitizeFieldKey((string) ($_GET['field'] ?? ''));

        $all      = RequestedInviteeAddOn::listForAdmin($search, $sort, $order, $field);
        $total    = count($all);
        $requests = array_slice($all, 0, 10);
        ?>
        <div class="wrap">
            <h1 class="wp-heading-inline">Requested Invitee Add-Ons</h1>
            <hr class="wp-header-end">

            <?php $this->renderNotice($message, $error); ?>

            <p class="description" style="margin-bottom:16px;">
                Additional guests asked for by invitees on their dashboard, after sending their own RSVP.
                Approving adds the person to the invitation with the answers, contact details and photo sent in the request;
                denying keeps it on record.
                Guests see the result on their dashboard. Only invitations you switch on can ask: use the
                &ldquo;Additional Guest&rdquo; column in the event&rsquo;s Invited Invitees list.
            </p>

            <?php $this->renderNoticeForm(); ?>

            <?php $this->renderSearchBar(
                'eim-riar-search',
                'eim-riar-count',
                'eim-riar-loading',
                'Search by name, email, or who asked…',
                $total,
                $search,
                [
                    ['value' => 'first_name',       'label' => 'First Name'],
                    ['value' => 'last_name',         'label' => 'Last Name'],
                    ['value' => 'email',             'label' => 'Email'],
                    ['value' => 'phone',             'label' => 'Phone'],
                    ['value' => 'connection_group',  'label' => 'Requested By'],
                    ['value' => 'event',             'label' => 'Event'],
                    ['value' => 'status',            'label' => 'Status'],
                ],
                $field
            ); ?>

            <?php $this->renderBulkActions(
                'eim-riars-bulk-form',
                AdminMenu::tabUrl(AdminMenu::TAB_REQUESTED_INVITEES),
                'bulk_delete_riars',
                'eim_bulk_delete_riars'
            ); ?>

            <table id="eim-riars-table"
                   class="wp-list-table widefat fixed striped"
                   data-sort="<?= esc_attr($sort); ?>"
                   data-order="<?= esc_attr($order); ?>"
                   data-total="<?= esc_attr($total); ?>">
                <thead>
                    <tr>
                        <?= $this->renderLeadingHeaderCells('riars'); ?>
                        <th style="width:8%;"><?= $this->sortLink('First Name', 'first_name', AdminMenu::PAGE_EVENTS_MANAGER, $sort, $order, $search, ['tab' => AdminMenu::TAB_REQUESTED_INVITEES]); ?></th>
                        <th style="width:8%;"><?= $this->sortLink('Last Name', 'last_name', AdminMenu::PAGE_EVENTS_MANAGER, $sort, $order, $search, ['tab' => AdminMenu::TAB_REQUESTED_INVITEES]); ?></th>
                        <th style="width:13%;"><?= $this->sortLink('Email', 'email', AdminMenu::PAGE_EVENTS_MANAGER, $sort, $order, $search, ['tab' => AdminMenu::TAB_REQUESTED_INVITEES]); ?></th>
                        <th style="width:9%;"><?= $this->sortLink('Phone', 'phone', AdminMenu::PAGE_EVENTS_MANAGER, $sort, $order, $search, ['tab' => AdminMenu::TAB_REQUESTED_INVITEES]); ?></th>
                        <th style="width:14%;"><?= $this->sortLink('Requested By', 'connection_group_name', AdminMenu::PAGE_EVENTS_MANAGER, $sort, $order, $search, ['tab' => AdminMenu::TAB_REQUESTED_INVITEES]); ?></th>
                        <th style="width:14%;"><?= $this->sortLink('Event', 'event_name', AdminMenu::PAGE_EVENTS_MANAGER, $sort, $order, $search, ['tab' => AdminMenu::TAB_REQUESTED_INVITEES]); ?></th>
                        <th style="width:7%;">Details</th>
                        <th style="width:9%;"><?= $this->sortLink('Status', 'status', AdminMenu::PAGE_EVENTS_MANAGER, $sort, $order, $search, ['tab' => AdminMenu::TAB_REQUESTED_INVITEES]); ?></th>
                        <th style="width:7%;"><?= $this->sortLink('Requested', 'created_at', AdminMenu::PAGE_EVENTS_MANAGER, $sort, $order, $search, ['tab' => AdminMenu::TAB_REQUESTED_INVITEES]); ?></th>
                        <th style="width:7%;">Actions</th>
                    </tr>
                </thead>
                <tbody id="eim-riars-table-body">
                    <?php $this->renderRows($requests, $search); ?>
                </tbody>
            </table>
            <?php $this->renderPaginationBar('eim-riar-search'); ?>

            <?php if (empty($requests) && $search === ''): ?>
                <p style="margin-top:12px;">No add-on requests yet. They will appear here when invitees send them from their dashboard.</p>
            <?php endif; ?>
        </div>

        <?php $this->renderGuestRequestModal(); ?>
        <?php
    }

    /**
     * Renders table rows for both the initial page load and AJAX responses.
     *
     * @param RequestedInviteeAddOn[] $requests
     * @param string                  $search
     * @return void
     */
    private function renderRows(array $requests, string $search = '', int $offset = 0): void
    {
        if (empty($requests)) {
            $msg = $search !== '' ? 'No results found based upon search criteria.' : 'No requests found.';
            echo $this->renderNoResultsRow($msg);
            return;
        }

        foreach ($requests as $i => $req) {
            $eventUrl   = $req->eventId
                ? AdminMenu::tabUrl(AdminMenu::TAB_EVENTS, ['action' => 'edit', 'id' => $req->eventId])
                : null;
            $deleteUrl  = wp_nonce_url(
                AdminMenu::tabUrl(AdminMenu::TAB_REQUESTED_INVITEES, ['action' => 'delete_riar', 'id' => $req->id]),
                'eim_delete_riar_' . $req->id
            );

            ?>
            <tr data-riar-id="<?= esc_attr($req->id); ?>" data-request="<?= esc_attr($this->guestRequestData($req)); ?>">
                <?= $this->renderLeadingCells('eim-riars-bulk-form', 'riars', $req->id, $req->fullName(), $offset + $i + 1); ?>
                <td class="eim-riar-first-name"><?= esc_html($req->firstName); ?></td>
                <td class="eim-riar-last-name"><?= esc_html($req->lastName); ?></td>
                <td class="eim-riar-email"><?= esc_html($req->email ?: '—'); ?></td>
                <td class="eim-riar-phone"><?= esc_html($req->phone ?: '—'); ?></td>
                <td><?= $this->guestRequestOwnerLink($req); ?></td>
                <td>
                    <?php if ($req->eventName && $eventUrl): ?>
                        <a href="<?= esc_url($eventUrl); ?>"><?= esc_html($req->eventName); ?></a>
                    <?php else: ?>
                        <span style="color:#999;">—</span>
                    <?php endif; ?>
                </td>
                <td>
                    <button type="button"
                            class="button button-small eim-riar-details-btn"
                            aria-label="<?= esc_attr('View details for ' . $req->fullName()); ?>">
                        Details
                    </button>
                </td>
                <td class="eim-riar-status-cell">
                    <?= $this->guestRequestBadge($req); ?>
                </td>
                <td>
                    <span style="white-space:nowrap;"><?= esc_html(date('M j, Y', strtotime($req->createdAt))); ?></span>
                </td>
                <td>
                    <a href="<?= esc_url($deleteUrl); ?>"
                       onclick="return confirm('Delete this request from <?= esc_js($req->fullName()); ?>?');">Delete</a>
                </td>
            </tr>
            <?php
        }
    }

    /** Where the "a guest was requested" email goes. */
    private function renderNoticeForm(): void
    {
        $saved = (string) get_option(GuestRequestNotice::OPTION_EMAILS, '');
        $admin = (string) get_option('admin_email', '');
        ?>
        <form method="post" action="<?= esc_url(AdminMenu::tabUrl(AdminMenu::TAB_REQUESTED_INVITEES)); ?>" style="margin-bottom:16px;">
            <?php wp_nonce_field('eim_save_riar_notice'); ?>
            <input type="hidden" name="eim_action" value="save_riar_notice">
            <label for="eim-riar-notice-emails"><strong>Email new requests to</strong></label><br>
            <input type="text"
                   id="eim-riar-notice-emails"
                   name="notice_emails"
                   class="regular-text"
                   value="<?= esc_attr($saved); ?>"
                   placeholder="<?= esc_attr($admin); ?>">
            <button type="submit" class="button">Save</button>
            <p class="description">Separate several addresses with commas. Left blank, they go to the site&rsquo;s admin email<?= $admin !== '' ? ' (' . esc_html($admin) . ')' : ''; ?>.</p>
        </form>
        <?php
    }

    // -------------------------------------------------------------------------
    // Form submission handlers
    // -------------------------------------------------------------------------

    private function handleSaveNotice(): void
    {
        if (!wp_verify_nonce($_POST['_wpnonce'] ?? '', 'eim_save_riar_notice')) {
            wp_die('Security check failed.');
        }

        $emails = GuestRequestNotice::parse(sanitize_text_field(wp_unslash($_POST['notice_emails'] ?? '')));

        if ($emails['invalid'] !== []) {
            wp_redirect(AdminMenu::tabUrl(AdminMenu::TAB_REQUESTED_INVITEES, ['eim_error' => 'riar_notice_invalid']));
            exit;
        }

        update_option(GuestRequestNotice::OPTION_EMAILS, implode(', ', $emails['valid']), false);

        wp_redirect(AdminMenu::tabUrl(AdminMenu::TAB_REQUESTED_INVITEES, ['eim_message' => 'riar_notice_saved']));
        exit;
    }

    private function handleDelete(): void
    {
        $id    = (int) ($_GET['id'] ?? 0);
        $nonce = (string) ($_GET['_wpnonce'] ?? '');

        if (!wp_verify_nonce($nonce, 'eim_delete_riar_' . $id)) {
            wp_die('Security check failed.');
        }

        RequestedInviteeAddOn::delete($id);

        wp_redirect(AdminMenu::tabUrl(AdminMenu::TAB_REQUESTED_INVITEES, ['eim_message' => 'riar_deleted']));
        exit;
    }

    private function handleBulkDelete(): void
    {
        if (!wp_verify_nonce($_POST['_wpnonce'] ?? '', 'eim_bulk_delete_riars')) {
            wp_die('Security check failed.');
        }

        if ($this->requestedBulkAction() !== 'delete') {
            wp_redirect(AdminMenu::tabUrl(AdminMenu::TAB_REQUESTED_INVITEES, ['eim_error' => 'bulk_invalid_action']));
            exit;
        }

        $ids = $this->bulkActionIds();
        if (empty($ids)) {
            wp_redirect(AdminMenu::tabUrl(AdminMenu::TAB_REQUESTED_INVITEES, ['eim_error' => 'bulk_no_selection']));
            exit;
        }

        foreach ($ids as $id) {
            RequestedInviteeAddOn::delete($id);
        }

        wp_redirect(AdminMenu::tabUrl(AdminMenu::TAB_REQUESTED_INVITEES, ['eim_message' => 'bulk_deleted']));
        exit;
    }

    // -------------------------------------------------------------------------
    // Private utilities
    // -------------------------------------------------------------------------

    /** What to tell the admin when RequestedInviteeAddOn::approve() refuses (nothing was changed). */
    private function approvalErrorMessage(string $error, string $detail = ''): string
    {
        return match ($error) {
            'not_found'          => 'This request no longer exists. Reload the page.',
            'already_approved',
            'already_reviewed'   => 'This request was already reviewed, or the guest cancelled it. Reload the page to see its status.',
            'invitation_missing' => 'The invitation this request came from no longer exists, or has no QR code.',
            'event_full'         => 'The event has reached its maximum number of invitees. Raise the maximum on the event, then approve again.',
            'email_in_use'       => 'That email address belongs to another invitee. Correct or clear it, then approve again.',
            'already_invited'    => 'This person is already invited to this event.',
            'answers_outdated'   => trim('Their answers no longer fit the event. ' . $detail) . ' Put the missing option back and approve again, or deny this request and ask them to send a new one.',
            default              => 'Could not approve the request. Nothing was changed; please try again.',
        };
    }

    /**
     * Validates a sort column key against the allowed list.
     *
     * @param string $key
     * @return string
     */
    private function sanitizeSortKey(string $key): string
    {
        $key = sanitize_key($key);
        return in_array($key, ['first_name', 'last_name', 'email', 'phone', 'connection_group_name', 'event_name', 'status', 'created_at'], true)
            ? $key : 'created_at';
    }

    /**
     * Validates a search field key against the allowed list.
     *
     * @param string $field
     * @return string
     */
    private function sanitizeFieldKey(string $field): string
    {
        $field = sanitize_key($field);
        return in_array($field, ['first_name', 'last_name', 'email', 'phone', 'connection_group', 'event', 'status'], true)
            ? $field : '';
    }
}
