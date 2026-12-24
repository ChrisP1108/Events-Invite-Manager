<?php

declare(strict_types=1);

namespace EventsInviteManager\Admin;

if (!defined('ABSPATH')) exit;

use EventsInviteManager\Models\FileAttachment;

/**
 * Shared rendering helpers for the plugin's admin page classes.
 */
abstract class AbstractAdminPage
{
    /**
     * Renders the search/filter bar used above list tables.
     *
     * Outputs a shared .eim-list-table-controls wrapper containing a search
     * input, an optional column-filter dropdown, a live result-count label,
     * and a WordPress spinner element. JavaScript on each page drives the
     * AJAX refresh; this method is purely responsible for the initial
     * server-rendered markup.
     *
     * @param string                              $inputId        HTML id for the <input type="search">.
     * @param string                              $countId        HTML id for the result-count <span>.
     * @param string                              $spinnerId      HTML id for the spinner <span>.
     * @param string                              $placeholder    Visible placeholder and accessible label text.
     * @param int                                 $count          Initial row count shown before any search.
     * @param string                              $currentSearch  Current search value pre-filled into the input.
     * @param array<int,array{value:string,label:string}> $filterOptions Column options for the field dropdown.
     * @param string                              $currentField   Currently selected field option value.
     * @param int|null                            $filteredCount  Row count after server-applied filters (e.g. ones
     *                                                            restored from the URL), shown in the count label.
     *                                                            Visibility still uses the unfiltered $count.
     *                                                            Defaults to $count.
     * @return void
     */
    protected function renderSearchBar(
        string $inputId,
        string $countId,
        string $spinnerId,
        string $placeholder,
        int    $count,
        string $currentSearch  = '',
        array  $filterOptions  = [],
        string $currentField   = '',
        ?int   $filteredCount  = null
    ): void {
        // Fewer than two items and no active filter — a search bar is redundant.
        if ($count < 2 && $currentSearch === '' && $currentField === '') {
            return;
        }
        ?>
        <div class="eim-list-table-controls">
            <label class="screen-reader-text" for="<?= esc_attr($inputId); ?>"><?= esc_html($placeholder); ?></label>
            <input type="search"
                   id="<?= esc_attr($inputId); ?>"
                   class="regular-text"
                   value="<?= esc_attr($currentSearch); ?>"
                   placeholder="<?= esc_attr($placeholder); ?>"
                   autocomplete="off">
            <?php if (!empty($filterOptions)): ?>
                <label class="screen-reader-text" for="<?= esc_attr($inputId); ?>-field">Search in column</label>
                <select id="<?= esc_attr($inputId); ?>-field" class="eim-search-field-select">
                    <option value="">Any</option>
                    <?php foreach ($filterOptions as $option): ?>
                        <option value="<?= esc_attr($option['value']); ?>"
                                <?= selected($currentField, $option['value'], false); ?>>
                            <?= esc_html($option['label']); ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            <?php endif; ?>
            <label class="screen-reader-text" for="<?= esc_attr($inputId); ?>-per-page">Per page</label>
            <select id="<?= esc_attr($inputId); ?>-per-page" class="eim-per-page-select">
                <option value="5">5 / page</option>
                <option value="10" selected>10 / page</option>
                <option value="25">25 / page</option>
                <option value="50">50 / page</option>
                <option value="100">100 / page</option>
            </select>
            <?php $shown = $filteredCount ?? $count; ?>
            <span id="<?= esc_attr($countId); ?>" class="description">
                <?= esc_html($shown); ?> result<?= $shown === 1 ? '' : 's'; ?>
            </span>
            <span id="<?= esc_attr($spinnerId); ?>" class="spinner" aria-hidden="true"></span>
        </div>
        <?php
    }

    /**
     * Outputs the pagination nav placeholder used by window.eimRenderPagination().
     *
     * The element starts hidden; JS shows and populates it after each AJAX response
     * whenever total results exceed the current per-page limit.
     *
     * @param string $inputId The same $inputId passed to renderSearchBar() for this table.
     * @return void
     */
    protected function renderPaginationBar(string $inputId): void
    {
        echo '<nav id="' . esc_attr($inputId) . '-pagination" class="eim-pagination-nav" hidden aria-label="Pagination"></nav>';
    }

    /**
     * Returns the validated per-page size from the request, defaulting to 10.
     *
     * Shared by every paginated list handler so the allowlist and fallback live
     * in one place. Values outside the allowlist (including a missing param)
     * fall back to 10.
     *
     * @return int One of 5, 10, 25, 50, 100.
     */
    protected function perPageParam(): int
    {
        $perPage = (int) ($_GET['per_page'] ?? 10);

        return in_array($perPage, [5, 10, 25, 50, 100], true) ? $perPage : 10;
    }

    /**
     * Renders the reusable bulk action control shown above list tables.
     *
     * Row checkboxes live inside the table and point back to this form via the
     * HTML form attribute, allowing the controls to sit between search and table.
     *
     * @param string               $formId      Unique form id used by row checkbox form attributes.
     * @param string               $actionUrl   Form submit URL.
     * @param string               $eimAction   eim_action value dispatched by AdminMenu.
     * @param string               $nonceAction Nonce action used for wp_nonce_field().
     * @param array<string,string|int> $hiddenFields Extra hidden fields to submit with the bulk action.
     * @return void
     */
    protected function renderBulkActions(
        string $formId,
        string $actionUrl,
        string $eimAction,
        string $nonceAction,
        array  $hiddenFields = []
    ): void {
        ?>
        <form id="<?= esc_attr($formId); ?>"
              class="eim-bulk-actions"
              method="post"
              action="<?= esc_url($actionUrl); ?>"
              data-eim-bulk-form>
            <?php wp_nonce_field($nonceAction); ?>
            <input type="hidden" name="eim_action" value="<?= esc_attr($eimAction); ?>">
            <?php foreach ($hiddenFields as $name => $value): ?>
                <input type="hidden" name="<?= esc_attr((string) $name); ?>" value="<?= esc_attr((string) $value); ?>">
            <?php endforeach; ?>
            <label class="screen-reader-text" for="<?= esc_attr($formId); ?>-action">Bulk action</label>
            <select id="<?= esc_attr($formId); ?>-action" name="bulk_action">
                <option value="">Bulk actions</option>
                <option value="delete">Delete</option>
            </select>
            <button type="submit" class="button">Apply</button>
        </form>
        <?php
    }

    protected function renderBulkActionFormShell(
        string $formId,
        string $actionUrl,
        string $eimAction,
        string $nonceAction,
        array  $hiddenFields = []
    ): void {
        ?>
        <form id="<?= esc_attr($formId); ?>"
              method="post"
              action="<?= esc_url($actionUrl); ?>"
              data-eim-bulk-form
              hidden>
            <?php wp_nonce_field($nonceAction); ?>
            <input type="hidden" name="eim_action" value="<?= esc_attr($eimAction); ?>">
            <?php foreach ($hiddenFields as $name => $value): ?>
                <input type="hidden" name="<?= esc_attr((string) $name); ?>" value="<?= esc_attr((string) $value); ?>">
            <?php endforeach; ?>
        </form>
        <?php
    }

    protected function renderBulkActionControls(string $formId): void
    {
        ?>
        <div class="eim-bulk-actions">
            <label class="screen-reader-text" for="<?= esc_attr($formId); ?>-action">Bulk action</label>
            <select id="<?= esc_attr($formId); ?>-action" name="bulk_action" form="<?= esc_attr($formId); ?>">
                <option value="">Bulk actions</option>
                <option value="delete">Delete</option>
            </select>
            <button type="submit" class="button" form="<?= esc_attr($formId); ?>">Apply</button>
        </div>
        <?php
    }

    protected function renderBulkSelectHeader(string $group): string
    {
        return sprintf(
            '<input type="checkbox" class="eim-bulk-select-all" data-eim-bulk-group="%s" aria-label="%s">',
            esc_attr($group),
            esc_attr__('Select all visible rows', 'events-invite-manager')
        );
    }

    protected function renderBulkSelectCell(string $formId, string $group, int $id, string $label): string
    {
        return sprintf(
            '<td class="eim-bulk-select-cell"><input type="checkbox" form="%s" class="eim-bulk-select-row" data-eim-bulk-group="%s" name="bulk_ids[]" value="%d" aria-label="%s"></td>',
            esc_attr($formId),
            esc_attr($group),
            $id,
            esc_attr(sprintf(__('Select %s', 'events-invite-manager'), $label))
        );
    }

    /**
     * Emits the leading "#" row-number + bulk-select header cells for a standard
     * list table. Use this in place of hand-written leading <th> markup so future
     * cross-cutting changes to the leading columns touch only this class.
     *
     * @param string $group Bulk-select group identifier (matches renderLeadingCells()).
     * @return string
     */
    protected function renderLeadingHeaderCells(string $group): string
    {
        return '<th class="eim-row-num-col" style="width:30px;">#</th>'
             . '<th class="eim-bulk-select-column" style="width:36px;">'
             . $this->renderBulkSelectHeader($group)
             . '</th>';
    }

    /**
     * Emits the leading "#" row-number + bulk-select body cells for one row.
     *
     * @param string $formId    HTML id of the bulk-action form the checkbox submits to.
     * @param string $group     Bulk-select group identifier (matches renderLeadingHeaderCells()).
     * @param int    $id        Record ID for the checkbox value.
     * @param string $label     Aria-label text for the checkbox.
     * @param int    $rowNumber Already-computed 1-based display number ($offset + $i + 1).
     * @return string
     */
    protected function renderLeadingCells(string $formId, string $group, int $id, string $label, int $rowNumber): string
    {
        return '<td class="eim-row-num">' . (int) $rowNumber . '</td>'
             . $this->renderBulkSelectCell($formId, $group, $id, $label);
    }

    /**
     * Returns a standard "no results" table row.
     *
     * The colspan of 100 is clamped by the browser to the actual number of
     * columns, so the row always spans the full table and never needs adjusting
     * when columns are added or removed.
     *
     * @param string $message Message to display (escaped here).
     * @return string
     */
    protected function renderNoResultsRow(string $message): string
    {
        return '<tr class="eim-no-results"><td colspan="100">' . esc_html($message) . '</td></tr>';
    }

    /**
     * Returns sanitized IDs from a submitted bulk action request.
     *
     * @return int[]
     */
    protected function bulkActionIds(): array
    {
        $raw = wp_unslash($_POST['bulk_ids'] ?? []);
        if (!is_array($raw)) {
            return [];
        }

        return array_values(array_unique(array_filter(array_map('intval', $raw))));
    }

    protected function requestedBulkAction(): string
    {
        return sanitize_key(wp_unslash($_POST['bulk_action'] ?? ''));
    }

    protected function locationImageThumbnailMarkup(int $attachmentId, string $label): string
    {
        if ($attachmentId <= 0) {
            return '<span class="eim-location-image-empty" aria-hidden="true">—</span>';
        }

        $thumbUrl = wp_get_attachment_image_url($attachmentId, 'thumbnail');
        $fullUrl  = wp_get_attachment_image_url($attachmentId, 'full');

        if (!is_string($thumbUrl) || $thumbUrl === '' || !is_string($fullUrl) || $fullUrl === '') {
            return '<span class="eim-location-image-empty" aria-hidden="true">—</span>';
        }

        return sprintf(
            '<button type="button" class="button-link eim-location-image-thumb" data-full-src="%s" data-caption="%s" aria-label="%s"><img src="%s" alt="" loading="lazy"></button>',
            esc_url($fullUrl),
            esc_attr($label),
            esc_attr(sprintf(__('View full-size image for %s', 'events-invite-manager'), $label)),
            esc_url($thumbUrl)
        );
    }

    protected function giftImageThumbnailMarkup(int $attachmentId, string $label): string
    {
        if ($attachmentId <= 0) {
            return '<span class="eim-gift-image-empty" aria-hidden="true">—</span>';
        }

        $thumbUrl = wp_get_attachment_image_url($attachmentId, 'thumbnail');
        $fullUrl  = wp_get_attachment_image_url($attachmentId, 'full');

        if (!is_string($thumbUrl) || $thumbUrl === '' || !is_string($fullUrl) || $fullUrl === '') {
            return '<span class="eim-gift-image-empty" aria-hidden="true">—</span>';
        }

        return sprintf(
            '<button type="button" class="button-link eim-gift-image-thumb" data-full-src="%s" data-caption="%s" aria-label="%s"><img src="%s" alt="" loading="lazy"></button>',
            esc_url($fullUrl),
            esc_attr($label),
            esc_attr(sprintf(__('View full-size image for %s', 'events-invite-manager'), $label)),
            esc_url($thumbUrl)
        );
    }

    protected function lineItemImageThumbnailMarkup(int $attachmentId, string $label): string
    {
        if ($attachmentId <= 0) {
            return '<span class="eim-li-image-empty" aria-hidden="true">—</span>';
        }

        $thumbUrl = wp_get_attachment_image_url($attachmentId, 'thumbnail');
        $fullUrl  = wp_get_attachment_image_url($attachmentId, 'full');

        if (!is_string($thumbUrl) || $thumbUrl === '' || !is_string($fullUrl) || $fullUrl === '') {
            return '<span class="eim-li-image-empty" aria-hidden="true">—</span>';
        }

        return sprintf(
            '<button type="button" class="button-link eim-li-image-thumb" data-full-src="%s" data-caption="%s" aria-label="%s"><img src="%s" alt="" loading="lazy"></button>',
            esc_url($fullUrl),
            esc_attr($label),
            esc_attr(sprintf(__('View full-size image for %s', 'events-invite-manager'), $label)),
            esc_url($thumbUrl)
        );
    }

    /**
     * Renders a "Files" form field: the attached files plus an "Add Files"
     * button that opens the Media Library (any file type, multiple).
     * admin-file-attachments.js drives it; other scripts reach it through
     * window.eimFilePickers[$pickerId].
     *
     * Posts `attachment_ids[]` in display order, plus `attachment_ids_submitted`
     * so an empty list clears the files (see postedFileIds()).
     *
     * @param string                         $pickerId Unique element ID.
     * @param array<int,array<string,mixed>> $files    FileAttachment::describe() rows.
     * @param string                         $help     Extra help text shown under the field.
     */
    protected function filesFieldMarkup(string $pickerId, array $files, string $help = ''): string
    {
        ob_start();
        ?>
        <input type="hidden" name="attachment_ids_submitted" value="1">
        <div class="eim-files" id="<?= esc_attr($pickerId); ?>"
             data-files="<?= esc_attr((string) wp_json_encode(array_values($files))); ?>">
            <ul class="eim-files-list"></ul>
            <p class="eim-files-empty description">No files attached.</p>
            <p class="eim-files-actions">
                <button type="button" class="button eim-files-add">
                    <span class="dashicons dashicons-paperclip" aria-hidden="true"></span> Add Files
                </button>
            </p>
        </div>
        <p class="description" style="margin-top:6px;">
            Optional. Attach PDFs (invoices, quotes, contracts, receipts) or images from the WordPress Media Library, or upload new ones from the picker.
            <?= esc_html($help); ?>
            Removing a file here doesn't delete it from the Media Library.
        </p>
        <?php
        return (string) ob_get_clean();
    }

    /**
     * Compact file list for list-table rows: a paperclip and one link per file
     * (opens in a new tab).
     *
     * @param array<int,array<string,mixed>> $files FileAttachment::describe() rows.
     */
    protected function fileLinksMarkup(array $files): string
    {
        if (empty($files)) {
            return '';
        }

        $links = array_map(static fn(array $file): string => sprintf(
            '<a href="%s" target="_blank" rel="noopener" title="%s">%s</a>',
            esc_url((string) $file['url']),
            esc_attr(trim((string) $file['title'] . ($file['size'] !== '' ? ' (' . $file['size'] . ')' : ''))),
            esc_html((string) $file['filename'])
        ), $files);

        return sprintf(
            '<span class="eim-file-links"><span class="dashicons dashicons-paperclip" role="img" aria-label="%s"></span>%s</span>',
            esc_attr(sprintf(_n('%d file', '%d files', count($files), 'events-invite-manager'), count($files))),
            implode('<span aria-hidden="true">, </span>', $links)
        );
    }

    /**
     * Reads the attachment IDs posted by filesFieldMarkup().
     *
     * @return int[]|null Sanitized attachment IDs in order, or null when the form
     *                    had no Files field (leave the record's files unchanged).
     */
    protected function postedFileIds(): ?array
    {
        if (!isset($_POST['attachment_ids_submitted'])) {
            return null;
        }

        $raw = wp_unslash($_POST['attachment_ids'] ?? []);

        return FileAttachment::sanitizeIds(is_array($raw) ? $raw : []);
    }

    protected function inviteeImageThumbnailMarkup(int $attachmentId, string $label): string
    {
        if ($attachmentId <= 0) {
            return '<span class="eim-invitee-image-empty" aria-hidden="true">—</span>';
        }

        $thumbUrl = wp_get_attachment_image_url($attachmentId, 'thumbnail');
        $fullUrl  = wp_get_attachment_image_url($attachmentId, 'full');

        if (!is_string($thumbUrl) || $thumbUrl === '' || !is_string($fullUrl) || $fullUrl === '') {
            return '<span class="eim-invitee-image-empty" aria-hidden="true">—</span>';
        }

        return sprintf(
            '<button type="button" class="button-link eim-invitee-image-thumb" data-full-src="%s" data-caption="%s" aria-label="%s"><img src="%s" alt="" loading="lazy"></button>',
            esc_url($fullUrl),
            esc_attr($label),
            esc_attr(sprintf(__('View full-size image for %s', 'events-invite-manager'), $label)),
            esc_url($thumbUrl)
        );
    }

    /**
     * Builds a sortable column header link with AJAX data attributes and GET fallback.
     *
     * The rendered <a> tag carries data-sort and data-order attributes consumed
     * by the page-specific JavaScript to trigger an AJAX re-fetch. The href
     * provides a no-JS fallback that reloads the page with updated sort params.
     *
     * @param string $label        Visible column label.
     * @param string $key          Sort key (must be validated by the calling page).
     * @param string $pageSlug     Admin menu page slug for the GET fallback URL.
     * @param string $currentSort  Currently active sort key.
     * @param string $currentOrder Currently active sort direction ('asc' or 'desc').
     * @param string $search       Current search string to preserve in the fallback URL.
     * @return string              HTML anchor element (not escaped — caller must echo directly).
     */
    protected function sortLink(
        string $label,
        string $key,
        string $pageSlug,
        string $currentSort,
        string $currentOrder,
        string $search    = '',
        array  $extraArgs = []
    ): string {
        $isCurrent = $currentSort === $key;
        $nextOrder = $isCurrent && $currentOrder === 'asc' ? 'desc' : 'asc';

        // Extra args (e.g. action=edit&id=X) supply the base; sort params always win.
        $args = array_merge($extraArgs, ['page' => $pageSlug, 'sort' => $key, 'order' => $nextOrder]);

        if ($search !== '') {
            $args['s'] = $search;
        }

        $url       = add_query_arg($args, admin_url('admin.php'));
        $indicator = $isCurrent ? ($currentOrder === 'asc' ? '^' : 'v') : '';

        return sprintf(
            '<a href="%s" class="eim-sort-link" data-sort="%s" data-order="%s">%s <span aria-hidden="true">%s</span></a>',
            esc_url($url),
            esc_attr($key),
            esc_attr($nextOrder),
            esc_html($label),
            esc_html($indicator)
        );
    }

    /**
     * Sanitizes a sort direction string to 'asc' or 'desc'.
     *
     * @param string $order Raw order value from user input.
     * @return string
     */
    protected function sanitizeSortOrder(string $order): string
    {
        return strtolower($order) === 'desc' ? 'desc' : 'asc';
    }

    /**
     * Renders a generic error message with a back link.
     *
     * @param string $message Human-readable error text.
     * @param string $backUrl URL for the back link.
     * @return void
     */
    protected function renderError(string $message, string $backUrl): void
    {
        ?>
        <div class="wrap">
            <div class="notice notice-error">
                <p><?= esc_html($message); ?> <a href="<?= esc_url($backUrl); ?>">Go back.</a></p>
            </div>
        </div>
        <?php
    }

    /**
     * Renders an admin notice based on the eim_message / eim_error query params.
     *
     * @param string $messageKey Message key from the redirect URL.
     * @param string $errorKey   Error key from the redirect URL.
     * @param int    $count      Optional count used in bulk-operation messages.
     * @return void
     */
    protected function renderNotice(string $messageKey, string $errorKey = '', int $count = 0): void
    {
        $successes = [
            'event_created'         => 'Event created successfully.',
            'event_updated'         => 'Event updated successfully.',
            'event_deleted'         => 'Event deleted.',
            'invitee_created'       => 'Invitee added successfully.',
            'invitee_updated'       => 'Invitee updated successfully.',
            'invitee_deleted'       => 'Invitee deleted.',
            'event_invitee_added'   => 'Invitee(s) added to event successfully.',
            'event_invitee_removed' => 'Invitee removed from event.',
            'primary_updated'       => 'Primary recipient updated.',
            'invite_sent'           => 'Invite email sent successfully.',
            'invites_sent'          => "Sent {$count} invite email(s) to unsent groups.",
            'qr_codes_generated'    => "Generated {$count} QR code(s) for all invitation groups.",
            'qr_codes_deleted'      => "Deleted {$count} QR code(s) for this event.",
            'qr_domain_settings_saved' => 'QR code domain settings saved. Delete and regenerate existing QR codes for the change to take effect.',
            'lodging_created'       => 'Lodging location added successfully.',
            'lodging_updated'       => 'Lodging location updated successfully.',
            'lodging_deleted'       => 'Lodging location deleted.',
            'location_created'      => 'Location added successfully.',
            'location_updated'      => 'Location updated successfully.',
            'location_deleted'      => 'Location deleted.',
            'cg_created'            => 'Connection group created.',
            'cg_updated'            => 'Connection group updated.',
            'cg_deleted'            => 'Connection group deleted.',
            'cg_member_added'       => 'Member added to connection group.',
            'cg_member_removed'     => 'Member removed from connection group.',
            'menu_item_created'          => 'Menu item added to library.',
            'menu_item_updated'          => 'Menu item updated.',
            'menu_item_deleted'          => 'Menu item deleted from library.',
            'menu_item_added_to_event'   => 'Menu item added to event.',
            'menu_item_removed_from_event' => 'Menu item removed from event.',
            'budget_plan_created'        => 'Budget plan created.',
            'budget_plan_updated'        => 'Budget plan updated.',
            'budget_plan_deleted'        => 'Budget plan deleted.',
            'line_item_saved'            => 'Line item saved.',
            'line_item_deleted'          => 'Line item deleted.',
            'budget_item_created'        => 'Line item added to library.',
            'budget_item_updated'        => 'Line item updated.',
            'budget_item_deleted'        => 'Line item deleted from library.',
            'newsletter_created'         => 'Newsletter created.',
            'newsletter_updated'         => 'Newsletter updated.',
            'newsletter_deleted'         => 'Newsletter deleted.',
            'nl_tag_added'               => 'Tag added.',
            'nl_tag_deleted'             => 'Tag deleted.',
            'vendor_created'             => 'Vendor added to library.',
            'vendor_updated'             => 'Vendor updated.',
            'vendor_deleted'             => 'Vendor deleted.',
            'gift_created'               => 'Gift added to registry.',
            'gift_updated'               => 'Gift updated.',
            'gift_deleted'               => 'Gift deleted.',
            'gift_added_to_event'        => 'Gift added to event registry.',
            'gift_removed_from_event'    => 'Gift removed from event registry.',
            'seat_saved'                 => 'Seat assignment saved.',
            'riar_deleted'               => 'Request deleted.',
            'riar_notice_saved'          => 'Saved where new guest requests are emailed.',
            'category_created'           => 'Category created.',
            'category_updated'           => 'Category updated.',
            'category_deleted'           => 'Category deleted.',
            'bulk_deleted'               => 'Selected items deleted.',
            'child_event_linked'         => 'Event linked as a child successfully.',
            'child_event_unlinked'       => 'Event unlinked from its parent.',
            'child_event_reordered'      => 'Child event order updated.',
            'child_events_reconciled'    => "Resync complete — {$count} change(s) applied to child event guest lists.",
            'event_note_added'           => 'Note added.',
            'event_note_updated'         => 'Note updated.',
            'event_note_deleted'         => 'Note deleted.',
            'registry_integration_created'  => 'MyRegistry integration added. Its first sync is scheduled; use "Sync now" to import products right away.',
            'registry_integration_updated'  => 'Integration updated.',
            'registry_integration_deleted'  => 'Integration removed. Its cached products and local details were deleted; nothing changed on MyRegistry.',
            'registry_integration_enabled'  => 'Integration enabled and scheduled.',
            'registry_integration_disabled' => 'Integration disabled. It no longer syncs or appears to guests; its cached products are kept.',
            'registry_sync_queued'          => 'Sync queued. It runs on the next WP-Cron tick, usually within a minute; this page updates when it finishes.',
            'registry_gift_meta_saved'      => 'Gift details saved.',
            'registry_bulk_categories_saved' => 'Categories updated for the selected gifts.',
            'event_registry_sources_saved'  => 'External registries saved for this event.',
        ];

        $errors = [
            'name_required'              => 'Event name is required.',
            'cg_name_required'           => 'Connection group name is required.',
            'lodging_name_required'      => 'Location name is required.',
            'location_name_required'     => 'Location name is required.',
            'venue_invalid_location'     => 'Please select the venue from the locations library — free-text entries are not allowed.',
            'calendar_span_start_required' => 'Save the Date span requires a start date when an end date is set.',
            'calendar_span_invalid_range' => 'Save the Date span end date must be the same as or after the start date.',
            'lodging_invalid_location'   => 'Please select each lodging location from the locations library — free-text entries are not allowed.',
            'lodging_duplicate_location' => 'Each lodging location can only be added once per event.',
            'required_fields'            => 'First name and last name are required.',
            'invalid_email'              => 'Please enter a valid email address.',
            'invitee_required'           => 'Please select an existing invitee before adding them to this event.',
            'invitee_already_invited'    => 'That invitee is already assigned to this event.',
            'invitee_limit_reached'      => 'This event has reached its maximum invitee limit. Increase or remove the limit to add more invitees.',
            'invite_failed'              => 'Failed to send the invite email. Please check your email configuration.',
            'invite_no_email'            => 'This invitee does not have an email address on file, so no invite email was sent.',
            'group_not_found'            => 'Invitation group not found.',
            'lodging_create_failed'      => 'Could not add that lodging location. It may already be assigned to this event.',
            'not_found'                  => 'Invitee or event not found.',
            'invalid_request'            => 'Invalid request — one or more required items could not be found.',
            'menu_item_label_required'   => 'A label is required to add a menu item.',
            'menu_item_vendor_required'  => 'Create and select a vendor before saving a food or beverage item.',
            'line_item_label_required'   => 'A label is required for each line item.',
            'budget_item_label_required' => 'A label is required to save a line item.',
            'budget_item_save_failed'    => 'Could not save the line item. Please try again.',
            'budget_name_required'       => 'A plan name is required.',
            'budget_save_failed'         => 'Could not save the budget plan. Please try again.',
            'per_attending_needs_event'  => '"Per attending guest" mode requires an event to be selected.',
            'newsletter_title_required'  => 'A title is required for the newsletter.',
            'nl_tag_name_required'       => 'A tag name is required.',
            'vendor_name_required'       => 'A company name is required to save a vendor.',
            'gift_name_required'         => 'A gift name is required.',
            'category_name_required'     => 'A category name is required.',
            'bulk_no_selection'          => 'Select at least one item before applying a bulk action.',
            'bulk_invalid_action'        => 'Choose a valid bulk action before applying.',
            'event_note_required'        => 'Please enter a note.',
            'event_note_too_long'        => 'Notes can be up to 10,000 characters.',
            'event_note_invalid_event'   => 'Choose this event or one of its child events for the note.',
            'event_note_not_found'       => 'That note was not found for this event.',
            'event_note_save_failed'     => 'The note could not be saved. Please try again.',
            'registry_name_required'     => 'A display name is required.',
            'registry_url_invalid'       => 'Enter the registry\'s public myregistry.com URL; it must end with (or include) the numeric registry ID.',
            'registry_duplicate'         => 'An integration for this registry already exists. Assign that integration to more events instead of adding the registry twice.',
            'registry_not_found'         => 'That integration was not found.',
            'registry_gift_not_found'    => 'That gift is not in the integration\'s last successful sync.',
            'registry_bulk_no_category'  => 'Choose a category for that bulk action.',
            'registry_sync_running'      => 'A sync for this integration is already running.',
            'registry_sync_cooldown'     => 'This integration was synced moments ago. Please wait two minutes between syncs.',
            'registry_sync_retry_after'  => 'MyRegistry asked us to wait before syncing again. The next attempt is scheduled automatically.',
            'registry_sync_disabled'     => 'Enable the integration before syncing it.',
            'riar_notice_invalid'        => 'Nothing was saved: enter valid email addresses, separated by commas.',
            'qr_domain_invalid'          => 'Please enter a valid custom domain including https:// (e.g. https://example.com).',
            'child_event_readonly'                       => 'This event is a child of another event — its guest list is managed from the parent and cannot be edited here.',
            'child_event_removal_blocked'                => 'Cannot remove this invitee: they have already responded to one of this event\'s child events. Manage their response there first.',
            'child_event_unlink_blocked'                  => 'Cannot unlink this event: someone has already responded to it, or made a food/lodging/seating selection. Unlinking would discard that data.',
            'parent_event_delete_blocked_has_children'    => 'Cannot delete this event while it still has linked child events. Unlink or delete the children first.',
            'child_event_ineligible_not_found'            => 'That event could not be found.',
            'child_event_ineligible_already_a_child'      => 'That event is already a child of another event.',
            'child_event_ineligible_already_a_parent'     => 'That event already has its own child events — an event cannot have both a parent and children.',
            'child_event_ineligible_has_invitation_groups' => 'That event already has its own invitees and cannot be linked as a child without losing them.',
            'child_event_ineligible_has_invitees'         => 'That event already has invitees assigned and cannot be linked as a child without losing them.',
            'child_event_ineligible_update_failed'        => 'Could not link that event as a child. Please try again.',
            'child_event_ineligible_self_link'            => 'An event cannot be linked as its own child.',
            'child_event_ineligible_parent_is_a_child'    => 'This event is itself a child of another event — only one level of child events is supported.',
            'child_event_ineligible_sync_failed'          => 'Could not sync the guest list to this child event. Nothing was linked — please try again.',
            'child_event_ineligible_unknown'              => 'That event is not eligible to be linked as a child.',
            'child_event_sync_failed'                     => 'Could not sync this change to one or more child events. Please review the Invited Invitees and Child Events tabs, then use "Resync Guest List to Children" or try again.',
        ];

        if (isset($successes[$messageKey])) {
            echo '<div class="notice notice-success is-dismissible"><p>' . esc_html($successes[$messageKey]) . '</p></div>';
        }

        if (isset($errors[$errorKey])) {
            echo '<div class="notice notice-error is-dismissible"><p>' . esc_html($errors[$errorKey]) . '</p></div>';
        }
    }

    /**
     * Renders a multi-select typeahead category picker.
     *
     * The rendered container is picked up by EimCategoryPicker (admin-categories.js)
     * on DOMContentLoaded. Selected category IDs are submitted as hidden inputs
     * named $inputName (default "category_ids[]").
     *
     * @param string $containerId HTML id for the outer wrapper div.
     * @param array  $selected    Pre-selected categories — each must have keys id, name,
     *                            parent_name (string|null), and label (string).
     * @param string $nonce       Value of the eim_suggest_categories nonce.
     * @param string $inputName   Form field name for the submitted IDs.
     */
    protected function renderCategoryPicker(
        string $containerId,
        array  $selected,
        string $nonce,
        string $inputName = 'category_ids[]'
    ): void {
        $selectedJson = wp_json_encode(array_values($selected));
        ?>
        <div id="<?= esc_attr($containerId); ?>"
             class="eim-category-picker"
             data-nonce="<?= esc_attr($nonce); ?>"
             data-input-name="<?= esc_attr($inputName); ?>"
             data-selected="<?= esc_attr($selectedJson); ?>">
        </div>
        <?php
    }

    /**
     * Renders a typeahead event picker with a sortable, searchable selected-events table.
     *
     * The picker replaces the traditional checkbox fieldset wherever an admin needs to
     * associate one or more events with a record. JavaScript (EventPicker class) drives
     * the autocomplete search and the selected-items list.
     *
     * @param string $containerId  HTML id for the outer wrapper div.
     * @param array  $linked       Pre-formatted linked events. Each entry must be an
     *                             associative array with keys:
     *                               id (int), name (string), start_label (string),
     *                               end_label (string), start_raw (string), end_raw (string).
     * @param string $inputName    Form field name for the submitted IDs (default 'event_ids[]').
     * @return void
     */
    protected function renderEventPicker(string $containerId, array $linked, string $inputName = 'event_ids[]'): void
    {
        $count = count($linked);
        ?>
        <div id="<?= esc_attr($containerId); ?>" class="eim-event-picker"
             data-input-name="<?= esc_attr($inputName); ?>">

            <?php /* --- autocomplete search row --- */ ?>
            <div style="display:flex;align-items:center;gap:8px;margin-bottom:8px;">
                <div class="eim-event-picker-positioner" style="position:relative;display:inline-block;">
                    <input type="text" class="eim-event-picker-search regular-text"
                           placeholder="Search events to add…" autocomplete="off">
                </div>
            </div>

            <?php /* --- selected events list --- */ ?>
            <div class="eim-event-picker-list-wrap"<?= $count === 0 ? ' style="display:none;"' : ''; ?>>

                <?php /* filter bar — hidden by JS when < 2 rows */ ?>
                <div class="eim-event-picker-filter-bar"
                     style="margin-bottom:6px;<?= $count < 2 ? 'display:none;' : ''; ?>">
                    <label class="screen-reader-text"
                           for="<?= esc_attr($containerId); ?>-filter">Filter selected events</label>
                    <input type="search"
                           id="<?= esc_attr($containerId); ?>-filter"
                           class="eim-event-picker-filter regular-text"
                           placeholder="Filter selected events…"
                           autocomplete="off">
                    <span class="eim-event-picker-count description">
                        <?= esc_html($count); ?> event<?= $count === 1 ? '' : 's'; ?>
                    </span>
                </div>

                <table class="eim-event-picker-table wp-list-table widefat fixed striped"
                       data-sort="name" data-order="asc">
                    <thead>
                        <tr>
                            <th>
                                <a href="#" class="eim-sort-link eim-event-sort"
                                   data-sort="name" data-order="desc">
                                    Event Name <span aria-hidden="true">^</span>
                                </a>
                            </th>
                            <th style="width:26%;">
                                <a href="#" class="eim-sort-link eim-event-sort"
                                   data-sort="start" data-order="asc">
                                    Start <span aria-hidden="true"></span>
                                </a>
                            </th>
                            <th style="width:26%;">
                                <a href="#" class="eim-sort-link eim-event-sort"
                                   data-sort="end" data-order="asc">
                                    End <span aria-hidden="true"></span>
                                </a>
                            </th>
                            <th style="width:8%;">Actions</th>
                        </tr>
                    </thead>
                    <tbody class="eim-event-picker-tbody">
                        <?php foreach ($linked as $ev): ?>
                        <tr data-event-id="<?= esc_attr($ev['id']); ?>"
                            data-name="<?= esc_attr(strtolower($ev['name'])); ?>"
                            data-start="<?= esc_attr($ev['start_raw']); ?>"
                            data-end="<?= esc_attr($ev['end_raw']); ?>">
                            <td><?= esc_html($ev['name']); ?></td>
                            <td><?= esc_html($ev['start_label'] ?: '—'); ?></td>
                            <td><?= esc_html($ev['end_label']   ?: '—'); ?></td>
                            <td>
                                <button type="button"
                                        class="button button-small eim-event-picker-remove">Remove</button>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>

            <?php /* hidden inputs submitted with the form */ ?>
            <div class="eim-event-picker-hidden-inputs">
                <?php foreach ($linked as $ev): ?>
                <input type="hidden"
                       name="<?= esc_attr($inputName); ?>"
                       value="<?= esc_attr($ev['id']); ?>"
                       data-event-id="<?= esc_attr($ev['id']); ?>">
                <?php endforeach; ?>
            </div>
        </div>
        <?php
    }
}
