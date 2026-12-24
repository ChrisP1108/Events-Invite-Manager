<?php

declare(strict_types=1);

namespace EventsInviteManager\Admin\Pages\EventsManager\SubPages;

if (!defined('ABSPATH')) exit;

use EventsInviteManager\Admin\AbstractAdminPage;
use EventsInviteManager\Admin\AdminMenu;
use EventsInviteManager\Models\Event;
use EventsInviteManager\Services\Registry\RegistryNormalizer;
use EventsInviteManager\Services\Registry\RegistryScheduler;
use EventsInviteManager\Services\Registry\RegistryService;
use EventsInviteManager\Services\Registry\RegistrySettings;
use EventsInviteManager\Services\Registry\RegistrySyncLock;
use EventsInviteManager\Services\Registry\RegistrySyncService;

/**
 * Gifts & Registry → API Integrations: MyRegistry integrations, their sync
 * status and every cached product, plus the event-level "External registries"
 * section on an event's Gifts & Registry tab.
 *
 *   ?page=eim-events-manager&tab=gifts&view=integrations                         list
 *   …&view=integrations&action=add | edit&id=N                                   form
 *   …&view=integrations&action=items&id=N                                        cached products
 *   …&view=integrations&action=edit_gift&id=N&gift_id=G                          local display details
 *
 * Imported prices, quantities and purchase states are read-only: they come
 * from MyRegistry and change there. Administrators edit only the local
 * description and categories shown on the site.
 */
final class RegistryIntegrationsPage extends AbstractAdminPage
{
    public const VIEW = 'integrations';

    private const STATUS_LABELS = [
        RegistryNormalizer::STATUS_AVAILABLE    => 'Available',
        RegistryNormalizer::STATUS_PARTIAL      => 'Partially purchased',
        RegistryNormalizer::STATUS_PURCHASED    => 'Fully purchased',
        RegistryNormalizer::STATUS_UNAVAILABLE  => 'Unavailable',
        RegistryNormalizer::STATUS_NEEDS_REVIEW => 'Needs review',
    ];

    private const ISSUE_LABELS = [
        'purchase_link_untrusted'               => 'purchase link is not MyRegistry\'s Purchase Assistant for this gift',
        'no_requested_quantity'                 => 'requested quantity is 0',
        'purchased_flag_with_remaining'         => 'marked purchased but quantity remains',
        'quantity_met_without_purchased_flag'   => 'quantity met but not marked purchased',
        'partial_quantity_without_partial_flag' => 'some purchased but not marked partially purchased',
        'purchase_flag_without_quantity'        => 'marked purchased with no purchased quantity',
    ];

    private RegistryService $registry;
    private RegistrySettings $settings;
    private RegistrySyncService $sync;
    private RegistryScheduler $scheduler;

    public function __construct(RegistryService $registry, RegistrySyncService $sync, RegistryScheduler $scheduler)
    {
        $this->registry  = $registry;
        $this->settings  = $registry->settings();
        $this->sync      = $sync;
        $this->scheduler = $scheduler;
    }

    public static function url(array $params = []): string
    {
        return AdminMenu::tabUrl(AdminMenu::TAB_GIFTS, ['view' => self::VIEW] + $params);
    }

    public function handleAction(string $action): void
    {
        match ($action) {
            'save_registry_integration'     => $this->handleSave(),
            'delete_registry_integration'   => $this->handleDelete(),
            'bulk_delete_registry_integrations' => $this->handleBulkDelete(),
            'toggle_registry_integration'   => $this->handleToggle(),
            'sync_registry_integration'     => $this->handleSync(),
            'save_registry_gift_meta'       => $this->handleSaveGiftMeta(),
            'bulk_registry_gift_categories' => $this->handleBulkCategories(),
            'save_event_registry_sources'   => $this->handleSaveEventSources(),
            default                         => null,
        };
    }

    public function renderPage(): void
    {
        $action = sanitize_key($_GET['action'] ?? 'list');
        $id     = (int) ($_GET['id'] ?? 0);

        match ($action) {
            'add'       => $this->renderForm(null),
            'edit'      => $this->renderForm($this->settings->find($id)),
            'items'     => $this->renderItems($this->settings->find($id)),
            'edit_gift' => $this->renderGiftForm($this->settings->find($id), (int) ($_GET['gift_id'] ?? 0)),
            default     => $this->renderList(),
        };
    }

    /** "Local Gift Library | API Integrations" links shown at the top of both Gifts & Registry views. */
    public static function renderSubNav(string $current): void
    {
        $links = [
            'library'      => ['Local Gift Library', AdminMenu::tabUrl(AdminMenu::TAB_GIFTS)],
            self::VIEW     => ['API Integrations', self::url()],
        ];
        echo '<ul class="subsubsub eim-subnav">';
        $i = 0;
        foreach ($links as $key => [$label, $href]) {
            printf(
                '<li><a href="%s"%s>%s</a>%s</li>',
                esc_url($href),
                $key === $current ? ' class="current" aria-current="page"' : '',
                esc_html($label),
                ++$i < count($links) ? ' |' : ''
            );
        }
        echo '</ul><br class="clear">';
    }

    // =========================================================================
    // AJAX
    // =========================================================================

    public function handleAjaxSearchIntegrations(): void
    {
        check_ajax_referer('eim_search_registry_integrations_nonce', 'nonce');

        if (!current_user_can('manage_options')) {
            wp_send_json_error('Insufficient permissions.', 403);
        }

        $query   = sanitize_text_field(wp_unslash($_GET['query'] ?? ''));
        $field   = $this->sanitizeIntegrationField(sanitize_key($_GET['field'] ?? ''));
        $sort    = $this->sanitizeIntegrationSort(sanitize_key($_GET['sort'] ?? 'name'));
        $order   = $this->sanitizeSortOrder((string) ($_GET['order'] ?? 'asc'));
        $page    = max(1, (int) ($_GET['page'] ?? 1));
        $perPage = $this->perPageParam();
        $all     = $this->integrationRows($query, $field, $sort, $order);
        $rows    = array_slice($all, ($page - 1) * $perPage, $perPage);

        ob_start();
        $this->renderIntegrationRows($rows, $query, ($page - 1) * $perPage);
        wp_send_json_success(['html' => (string) ob_get_clean(), 'count' => count($all), 'total' => count($all)]);
    }

    public function handleAjaxSearchItems(): void
    {
        check_ajax_referer('eim_search_registry_gifts_nonce', 'nonce');

        if (!current_user_can('manage_options')) {
            wp_send_json_error('Insufficient permissions.', 403);
        }

        $integration = $this->settings->find((int) ($_GET['integration_id'] ?? 0));
        if ($integration === null) {
            wp_send_json_error('Integration not found.', 404);
        }

        $args    = $this->itemArgs($_GET);
        $page    = max(1, (int) ($_GET['page'] ?? 1));
        $perPage = $this->perPageParam();
        $all     = $this->registry->adminItems($integration, $args);
        $rows    = array_slice($all, ($page - 1) * $perPage, $perPage);

        ob_start();
        $this->renderItemRows($integration, $rows, $args['query'] !== '' || $args['status'] !== '' || $args['category'] !== '' || $args['retailer'] !== '', ($page - 1) * $perPage);
        wp_send_json_success(['html' => (string) ob_get_clean(), 'count' => count($all), 'total' => count($all)]);
    }

    /** Status panel HTML for polling while a sync is queued or running. */
    public function handleAjaxStatus(): void
    {
        check_ajax_referer('eim_registry_status_nonce', 'nonce');

        if (!current_user_can('manage_options')) {
            wp_send_json_error('Insufficient permissions.', 403);
        }

        $integration = $this->settings->find((int) ($_GET['integration_id'] ?? 0));
        if ($integration === null) {
            wp_send_json_error('Integration not found.', 404);
        }

        $status = $this->sync->displayStatus($integration['id']);

        ob_start();
        $this->renderStatusPanel($integration, $status);
        wp_send_json_success(['html' => (string) ob_get_clean(), 'state' => $status['state']]);
    }

    // =========================================================================
    // Action handlers
    // =========================================================================

    private function handleSave(): void
    {
        if (!wp_verify_nonce($_POST['_wpnonce'] ?? '', 'eim_save_registry_integration')) {
            wp_die('Security check failed.');
        }

        $id     = (int) ($_POST['integration_id'] ?? 0);
        $result = $this->settings->save($id, [
            'name'         => wp_unslash($_POST['name'] ?? ''),
            'registry_url' => wp_unslash($_POST['registry_url'] ?? ''),
            'enabled'      => !empty($_POST['enabled']),
            'interval'     => sanitize_key($_POST['interval'] ?? RegistrySettings::INTERVAL_HOURLY),
            'event_ids'    => array_map('intval', (array) ($_POST['event_ids'] ?? [])),
        ]);

        if ($result['error'] !== null) {
            $this->redirect(['action' => $id > 0 ? 'edit' : 'add', 'id' => $id ?: null, 'eim_error' => $result['error']]);
        }

        $integration = $result['integration'];
        $previous    = $result['previous'];

        // A different registry: the old snapshot, status, lease and metadata belong to the old one.
        if ($previous !== null && $previous['registry_id'] !== $integration['registry_id']) {
            $this->registry->store()->forgetIntegration($integration['id'], $previous['registry_id']);
            (new RegistrySyncLock())->forget('i' . $integration['id']);
        }

        $this->scheduler->clearIntegration($integration['id']);
        $this->scheduler->reconcile();

        $this->redirect(['eim_message' => $previous === null ? 'registry_integration_created' : 'registry_integration_updated']);
    }

    private function handleDelete(): void
    {
        $id = (int) ($_GET['id'] ?? 0);

        if (!wp_verify_nonce((string) ($_GET['_wpnonce'] ?? ''), 'eim_delete_registry_integration_' . $id)) {
            wp_die('Security check failed.');
        }

        $this->removeIntegration($id);
        $this->redirect(['eim_message' => 'registry_integration_deleted']);
    }

    private function handleBulkDelete(): void
    {
        if (!wp_verify_nonce($_POST['_wpnonce'] ?? '', 'eim_bulk_delete_registry_integrations')) {
            wp_die('Security check failed.');
        }
        if ($this->requestedBulkAction() !== 'delete') {
            $this->redirect(['eim_error' => 'bulk_invalid_action']);
        }

        $ids = $this->bulkActionIds();
        if ($ids === []) {
            $this->redirect(['eim_error' => 'bulk_no_selection']);
        }

        foreach ($ids as $id) {
            $this->removeIntegration($id);
        }

        $this->redirect(['eim_message' => 'bulk_deleted']);
    }

    /** Removal: configuration, schedule, snapshot, status, lease and the registry's local metadata. */
    private function removeIntegration(int $id): void
    {
        $removed = $this->settings->delete($id);
        $this->scheduler->clearIntegration($id);

        if ($removed !== null) {
            $this->registry->store()->forgetIntegration($id, $removed['registry_id']);
            (new RegistrySyncLock())->forget('i' . $id);
        }
    }

    private function handleToggle(): void
    {
        $id = (int) ($_POST['integration_id'] ?? 0);

        if (!wp_verify_nonce($_POST['_wpnonce'] ?? '', 'eim_toggle_registry_integration_' . $id)) {
            wp_die('Security check failed.');
        }

        $enable      = !empty($_POST['enable']);
        $integration = $this->settings->setEnabled($id, $enable);

        if ($integration === null) {
            $this->redirect(['eim_error' => 'registry_not_found']);
        }

        if (!$enable) {
            $this->scheduler->clearIntegration($id);
        }
        $this->scheduler->reconcile();

        $this->redirect(['eim_message' => $enable ? 'registry_integration_enabled' : 'registry_integration_disabled'] + $this->returnParams($id));
    }

    private function handleSync(): void
    {
        $id = (int) ($_POST['integration_id'] ?? 0);

        if (!wp_verify_nonce($_POST['_wpnonce'] ?? '', 'eim_sync_registry_integration_' . $id)) {
            wp_die('Security check failed.');
        }

        $result = $this->sync->queueManual($id);
        $params = $this->returnParams($id);

        $this->redirect(match ($result) {
            'queued'      => ['eim_message' => 'registry_sync_queued'] + $params,
            'running'     => ['eim_error' => 'registry_sync_running'] + $params,
            'cooldown'    => ['eim_error' => 'registry_sync_cooldown'] + $params,
            'retry_after' => ['eim_error' => 'registry_sync_retry_after'] + $params,
            'disabled'    => ['eim_error' => 'registry_sync_disabled'] + $params,
            default       => ['eim_error' => 'registry_not_found'],
        });
    }

    private function handleSaveGiftMeta(): void
    {
        $id     = (int) ($_POST['integration_id'] ?? 0);
        $giftId = (int) ($_POST['gift_id'] ?? 0);

        if (!wp_verify_nonce($_POST['_wpnonce'] ?? '', 'eim_save_registry_gift_meta_' . $id . '_' . $giftId)) {
            wp_die('Security check failed.');
        }

        $integration = $this->settings->find($id);
        if ($integration === null || !$this->snapshotHasGift($integration, $giftId)) {
            $this->redirect(['eim_error' => 'registry_gift_not_found']);
        }

        $this->registry->store()->saveMetadata(
            $integration['registry_id'],
            $giftId,
            wp_unslash((string) ($_POST['description'] ?? '')),
            $this->validCategoryIds((array) ($_POST['category_ids'] ?? []))
        );

        $this->redirect(['action' => 'items', 'id' => $id, 'eim_message' => 'registry_gift_meta_saved']);
    }

    private function handleBulkCategories(): void
    {
        $id = (int) ($_POST['integration_id'] ?? 0);

        if (!wp_verify_nonce($_POST['_wpnonce'] ?? '', 'eim_bulk_registry_gift_categories_' . $id)) {
            wp_die('Security check failed.');
        }

        $integration = $this->settings->find($id);
        if ($integration === null) {
            $this->redirect(['eim_error' => 'registry_not_found']);
        }

        $back     = ['action' => 'items', 'id' => $id];
        $action   = $this->requestedBulkAction();
        $category = $this->validCategoryIds([(int) ($_POST['bulk_category_id'] ?? 0)]);
        $giftIds  = array_values(array_filter($this->bulkActionIds(), fn(int $giftId): bool => $this->snapshotHasGift($integration, $giftId)));

        if (!in_array($action, ['add_category', 'remove_category', 'clear_categories'], true)) {
            $this->redirect($back + ['eim_error' => 'bulk_invalid_action']);
        }
        if ($giftIds === []) {
            $this->redirect($back + ['eim_error' => 'bulk_no_selection']);
        }
        if ($action !== 'clear_categories' && $category === []) {
            $this->redirect($back + ['eim_error' => 'registry_bulk_no_category']);
        }

        $meta    = $this->registry->store()->metadata($integration['registry_id']);
        $changes = [];

        foreach ($giftIds as $giftId) {
            $current = $meta[$giftId]['category_ids'] ?? [];
            $changes[$giftId] = ['category_ids' => match ($action) {
                'add_category'    => array_values(array_unique([...$current, ...$category])),
                'remove_category' => array_values(array_diff($current, $category)),
                default           => [],
            }];
        }

        $this->registry->store()->saveMetadataMany($integration['registry_id'], $changes);
        $this->redirect($back + ['eim_message' => 'registry_bulk_categories_saved']);
    }

    /** From an event's Gifts & Registry tab: its integrations and the local-gifts switch. */
    private function handleSaveEventSources(): void
    {
        $eventId = (int) ($_POST['event_id'] ?? 0);

        if (!wp_verify_nonce($_POST['_wpnonce'] ?? '', 'eim_save_event_registry_sources_' . $eventId)) {
            wp_die('Security check failed.');
        }

        $back = AdminMenu::tabUrl(AdminMenu::TAB_EVENTS, ['action' => 'edit', 'id' => $eventId]);

        if (Event::find($eventId) === null) {
            wp_safe_redirect(add_query_arg('eim_error', 'invalid_request', $back) . '#eim-etab-gifts');
            exit;
        }

        $known = array_keys($this->settings->all());
        $ids   = array_values(array_intersect(array_map('intval', (array) ($_POST['registry_integration_ids'] ?? [])), $known));

        $this->settings->setEventAssignments($eventId, $ids);
        $this->settings->setIncludeLocal($eventId, !empty($_POST['include_local_gifts']));

        wp_safe_redirect(add_query_arg('eim_message', 'event_registry_sources_saved', $back) . '#eim-etab-gifts');
        exit;
    }

    // =========================================================================
    // Rendering: integration list
    // =========================================================================

    private function renderList(): void
    {
        $message = sanitize_key($_GET['eim_message'] ?? '');
        $error   = sanitize_key($_GET['eim_error'] ?? '');
        $search  = sanitize_text_field(wp_unslash($_GET['s'] ?? ''));
        $field   = $this->sanitizeIntegrationField(sanitize_key($_GET['field'] ?? ''));
        $sort    = $this->sanitizeIntegrationSort(sanitize_key($_GET['sort'] ?? 'name'));
        $order   = $this->sanitizeSortOrder((string) ($_GET['order'] ?? 'asc'));
        $all     = $this->integrationRows($search, $field, $sort, $order);
        $total   = count($this->settings->all());
        $rows    = array_slice($all, 0, 10);
        $addUrl  = self::url(['action' => 'add']);
        $sortArgs = ['tab' => AdminMenu::TAB_GIFTS, 'view' => self::VIEW];
        ?>
        <div class="wrap">
            <h1 class="wp-heading-inline">Gifts &amp; Registry</h1>
            <a href="<?= esc_url($addUrl); ?>" class="page-title-action">Add MyRegistry Integration</a>
            <hr class="wp-header-end">
            <?php self::renderSubNav(self::VIEW); ?>

            <?php $this->renderNotice($message, $error); ?>

            <p class="description" style="margin-bottom:16px;">
                MyRegistry integrations import a registry's products on a schedule (hourly or every 30 minutes) and show the ones guests can still buy on the dashboard of each assigned event.
                Prices, quantities and purchases are read from MyRegistry and change only there. Guests buy through MyRegistry's Purchase Assistant; nothing is marked purchased on this site.
                Syncs run through WP-Cron, which needs regular site traffic or a server cron job calling <code>wp-cron.php</code> to stay on schedule.
            </p>

            <?php $this->renderSearchBar(
                'eim-registry-search',
                'eim-registry-count',
                'eim-registry-loading',
                'Search integrations…',
                $total,
                $search,
                [
                    ['value' => 'name',        'label' => 'Name'],
                    ['value' => 'registry_id', 'label' => 'Registry ID'],
                    ['value' => 'events',      'label' => 'Events'],
                    ['value' => 'status',      'label' => 'Status'],
                ],
                $field,
                count($all)
            ); ?>

            <?php $this->renderBulkActions('eim-registry-bulk-form', self::url(), 'bulk_delete_registry_integrations', 'eim_bulk_delete_registry_integrations'); ?>

            <table id="eim-registry-table" class="wp-list-table widefat fixed striped" style="margin-top:8px;"
                   data-sort="<?= esc_attr($sort); ?>" data-order="<?= esc_attr($order); ?>" data-total="<?= esc_attr(count($all)); ?>">
                <thead>
                    <tr>
                        <?= $this->renderLeadingHeaderCells('registry-integrations'); ?>
                        <th style="width:16%;"><?= $this->sortLink('Name', 'name', AdminMenu::PAGE_EVENTS_MANAGER, $sort, $order, $search, $sortArgs); ?></th>
                        <th style="width:9%;"><?= $this->sortLink('Registry ID', 'registry_id', AdminMenu::PAGE_EVENTS_MANAGER, $sort, $order, $search, $sortArgs); ?></th>
                        <th style="width:15%;"><?= $this->sortLink('Events', 'events', AdminMenu::PAGE_EVENTS_MANAGER, $sort, $order, $search, $sortArgs); ?></th>
                        <th style="width:13%;"><?= $this->sortLink('Status', 'status', AdminMenu::PAGE_EVENTS_MANAGER, $sort, $order, $search, $sortArgs); ?></th>
                        <th style="width:12%;"><?= $this->sortLink('Last successful sync', 'last_success', AdminMenu::PAGE_EVENTS_MANAGER, $sort, $order, $search, $sortArgs); ?></th>
                        <th style="width:10%;"><?= $this->sortLink('Next attempt', 'next_run', AdminMenu::PAGE_EVENTS_MANAGER, $sort, $order, $search, $sortArgs); ?></th>
                        <th style="width:10%;"><?= $this->sortLink('Products', 'products', AdminMenu::PAGE_EVENTS_MANAGER, $sort, $order, $search, $sortArgs); ?></th>
                        <th style="width:13%;">Actions</th>
                    </tr>
                </thead>
                <tbody id="eim-registry-table-body">
                    <?php if ($total === 0): ?>
                        <tr class="eim-no-results"><td colspan="100">No integrations yet. <a href="<?= esc_url($addUrl); ?>">Add your MyRegistry registry.</a></td></tr>
                    <?php else: ?>
                        <?php $this->renderIntegrationRows($rows, $search); ?>
                    <?php endif; ?>
                </tbody>
            </table>
            <?php $this->renderPaginationBar('eim-registry-search'); ?>
        </div>
        <?php
    }

    /** @param array<int, array<string,mixed>> $rows */
    private function renderIntegrationRows(array $rows, string $search = '', int $offset = 0): void
    {
        if ($rows === []) {
            echo $this->renderNoResultsRow($search !== '' ? 'No results found based upon search criteria.' : 'No integrations found.');
            return;
        }

        foreach ($rows as $i => $row) {
            $integration = $row['integration'];
            $id          = $integration['id'];
            $itemsUrl    = self::url(['action' => 'items', 'id' => $id]);
            $editUrl     = self::url(['action' => 'edit', 'id' => $id]);
            $deleteUrl   = wp_nonce_url(self::url(['action' => 'delete_registry_integration', 'id' => $id]), 'eim_delete_registry_integration_' . $id);
            $totals      = $row['totals'];
            ?>
            <tr>
                <?= $this->renderLeadingCells('eim-registry-bulk-form', 'registry-integrations', $id, $integration['name'], $offset + $i + 1); ?>
                <td>
                    <strong><a href="<?= esc_url($itemsUrl); ?>"><?= esc_html($integration['name']); ?></a></strong>
                    <br><span class="description"><?= esc_html($integration['interval'] === RegistrySettings::INTERVAL_30_MIN ? 'Every 30 minutes' : 'Hourly'); ?></span>
                </td>
                <td><a href="<?= esc_url($integration['registry_url']); ?>" target="_blank" rel="noopener noreferrer"><?= esc_html((string) $integration['registry_id']); ?></a></td>
                <td><?= $this->eventTags($integration['event_ids']); ?></td>
                <td><?= $this->statusBadge($integration, $row['status'], $row['freshness']); ?></td>
                <td><?= $this->timeCell((int) $row['status']['last_success_at']); ?></td>
                <td><?= $integration['enabled'] ? $this->timeCell((int) ($row['status']['next_run_at'] ?? 0), true) : '<span class="description">Disabled</span>'; ?></td>
                <td>
                    <?php if ($totals === null): ?>
                        <span style="color:#999;">—</span>
                    <?php else: ?>
                        <?= esc_html(sprintf('%d of %d', $totals['products_available'] + $totals['products_partially_purchased'], $totals['products'])); ?>
                        <br><span class="description">available to guests</span>
                    <?php endif; ?>
                </td>
                <td class="eim-registry-actions">
                    <a href="<?= esc_url($itemsUrl); ?>">View items</a> |
                    <a href="<?= esc_url($editUrl); ?>">Edit</a> |
                    <?php $this->renderSyncButton($integration, true); ?>
                    <?php $this->renderToggleButton($integration, true); ?> |
                    <a href="<?= esc_url($deleteUrl); ?>" class="eim-delete-link"
                       onclick="return confirm('Remove the integration &ldquo;<?= esc_js($integration['name']); ?>&rdquo;? Its cached products, sync history and local descriptions/categories are deleted. Nothing changes on MyRegistry.');">Remove</a>
                </td>
            </tr>
            <?php
        }
    }

    // =========================================================================
    // Rendering: integration form
    // =========================================================================

    private function renderForm(?array $integration): void
    {
        $isNew = $integration === null;
        if ($isNew && sanitize_key($_GET['action'] ?? '') === 'edit') {
            $this->renderError('Integration not found.', self::url());
            return;
        }

        $error  = sanitize_key($_GET['eim_error'] ?? '');
        $events = $isNew ? [] : $this->eventPickerData($integration['event_ids']);
        ?>
        <div class="wrap">
            <h1><?= esc_html($isNew ? 'Add MyRegistry Integration' : 'Edit Integration: ' . $integration['name']); ?></h1>
            <a href="<?= esc_url(self::url()); ?>">← Back to API Integrations</a>
            <hr class="wp-header-end">

            <?php $this->renderNotice('', $error); ?>

            <form method="post" action="<?= esc_url(self::url()); ?>">
                <?php wp_nonce_field('eim_save_registry_integration'); ?>
                <input type="hidden" name="eim_action" value="save_registry_integration">
                <input type="hidden" name="integration_id" value="<?= esc_attr($isNew ? 0 : $integration['id']); ?>">

                <table class="form-table" role="presentation">
                    <tr>
                        <th scope="row"><label for="eim_ri_name">Display name <span aria-hidden="true" style="color:#d63638;">*</span></label></th>
                        <td>
                            <input type="text" id="eim_ri_name" name="name" class="regular-text" required maxlength="<?= (int) RegistrySettings::NAME_MAX; ?>"
                                   value="<?= esc_attr($isNew ? '' : $integration['name']); ?>">
                            <p class="description">Shown to administrators only.</p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="eim_ri_url">Public MyRegistry URL <span aria-hidden="true" style="color:#d63638;">*</span></label></th>
                        <td>
                            <input type="url" id="eim_ri_url" name="registry_url" class="large-text" required
                                   placeholder="https://www.myregistry.com/wedding-registry/…/1234567"
                                   value="<?= esc_attr($isNew ? '' : $integration['registry_url']); ?>">
                            <p class="description">
                                The registry's public page on myregistry.com. Its numeric registry ID is read from the URL
                                <?php if (!$isNew): ?>(currently <strong><?= esc_html((string) $integration['registry_id']); ?></strong>)<?php endif; ?>.
                                Each registry can only have one integration; assign it to more events instead of adding it twice.
                                The MyRegistry API endpoint itself is fixed and can't be changed here.
                            </p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row">Status</th>
                        <td>
                            <label><input type="checkbox" name="enabled" value="1" <?= checked($isNew || $integration['enabled'], true, false); ?>> Enabled</label>
                            <p class="description">Disabled integrations stop syncing and are hidden from guests; their cached products are kept.</p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="eim_ri_interval">Sync every</label></th>
                        <td>
                            <select id="eim_ri_interval" name="interval">
                                <option value="<?= esc_attr(RegistrySettings::INTERVAL_HOURLY); ?>" <?= selected($isNew || $integration['interval'] === RegistrySettings::INTERVAL_HOURLY, true, false); ?>>Hour (default)</option>
                                <option value="<?= esc_attr(RegistrySettings::INTERVAL_30_MIN); ?>" <?= selected(!$isNew && $integration['interval'] === RegistrySettings::INTERVAL_30_MIN, true, false); ?>>30 minutes</option>
                            </select>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row">Events</th>
                        <td>
                            <?php $this->renderEventPicker('eim-registry-event-picker', $events, 'event_ids[]'); ?>
                            <p class="description" style="margin-top:8px;">Guests of these events see this registry's available gifts. Assignments can also be changed from each event's Gifts &amp; Registry tab.</p>
                        </td>
                    </tr>
                </table>

                <?php submit_button($isNew ? 'Add Integration' : 'Update Integration'); ?>
            </form>
        </div>
        <?php
    }

    // =========================================================================
    // Rendering: cached products
    // =========================================================================

    private function renderItems(?array $integration): void
    {
        if ($integration === null) {
            $this->renderError('Integration not found.', self::url());
            return;
        }

        $message  = sanitize_key($_GET['eim_message'] ?? '');
        $error    = sanitize_key($_GET['eim_error'] ?? '');
        $args     = $this->itemArgs($_GET);
        $status   = $this->sync->displayStatus($integration['id']);
        $all      = $this->registry->adminItems($integration, $args);
        $total    = count($this->registry->adminItems($integration));
        $rows     = array_slice($all, 0, 10);
        $sortArgs = ['tab' => AdminMenu::TAB_GIFTS, 'view' => self::VIEW, 'action' => 'items', 'id' => $integration['id']];
        $s        = $args['sort'];
        $o        = $args['order'];
        $q        = $args['query'];
        $filtered = $args['query'] !== '' || $args['status'] !== '' || $args['category'] !== '' || $args['retailer'] !== '';
        ?>
        <div class="wrap">
            <h1 class="wp-heading-inline"><?= esc_html($integration['name']); ?></h1>
            <a href="<?= esc_url(self::url(['action' => 'edit', 'id' => $integration['id']])); ?>" class="page-title-action">Edit Integration</a>
            <hr class="wp-header-end">
            <a href="<?= esc_url(self::url()); ?>">← Back to API Integrations</a>

            <?php $this->renderNotice($message, $error); ?>

            <div id="eim-registry-status" data-integration-id="<?= esc_attr($integration['id']); ?>" data-state="<?= esc_attr($status['state']); ?>" aria-live="polite">
                <?php $this->renderStatusPanel($integration, $status); ?>
            </div>

            <h2>Cached products</h2>
            <p class="description">
                Every product in the last successful sync, including fully purchased and unavailable ones. Guests only see available and partially purchased products.
                Prices, quantities and purchase states are read-only here; they come from MyRegistry. Edit a product to add a description or categories for the site.
            </p>

            <?php $this->renderSearchBar(
                'eim-registry-gift-search',
                'eim-registry-gift-count',
                'eim-registry-gift-loading',
                'Search products…',
                $total,
                $q,
                [
                    ['value' => 'title',       'label' => 'Title'],
                    ['value' => 'retailer',    'label' => 'Retailer'],
                    ['value' => 'description', 'label' => 'Description'],
                    ['value' => 'notes',       'label' => 'Registrant notes'],
                ],
                $args['field'],
                count($all)
            ); ?>

            <?php if ($total > 0): ?>
                <div class="eim-registry-filters">
                    <label for="eim-registry-gift-status">Status</label>
                    <select id="eim-registry-gift-status" data-filter="status">
                        <option value="">All items</option>
                        <?php foreach (self::STATUS_LABELS as $value => $label): ?>
                            <option value="<?= esc_attr($value); ?>" <?= selected($args['status'], $value, false); ?>><?= esc_html($label); ?></option>
                        <?php endforeach; ?>
                    </select>
                    <label for="eim-registry-gift-category">Category</label>
                    <select id="eim-registry-gift-category" data-filter="category">
                        <option value="">All categories</option>
                        <option value="uncategorized" <?= selected($args['category'], 'uncategorized', false); ?>>Uncategorized</option>
                        <?php foreach ($this->registry->categoryLibrary() as $cat): ?>
                            <option value="<?= esc_attr($cat['id']); ?>" <?= selected($args['category'], (string) $cat['id'], false); ?>><?= esc_html($cat['label']); ?></option>
                        <?php endforeach; ?>
                    </select>
                    <label for="eim-registry-gift-retailer">Retailer</label>
                    <select id="eim-registry-gift-retailer" data-filter="retailer">
                        <option value="">All retailers</option>
                        <?php foreach ($this->registry->retailers($integration) as $retailer): ?>
                            <option value="<?= esc_attr($retailer); ?>" <?= selected($args['retailer'], $retailer, false); ?>><?= esc_html($retailer); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <form id="eim-registry-gifts-bulk-form" class="eim-bulk-actions" method="post" action="<?= esc_url(self::url()); ?>" data-eim-bulk-form>
                    <?php wp_nonce_field('eim_bulk_registry_gift_categories_' . $integration['id']); ?>
                    <input type="hidden" name="eim_action" value="bulk_registry_gift_categories">
                    <input type="hidden" name="integration_id" value="<?= esc_attr($integration['id']); ?>">
                    <label class="screen-reader-text" for="eim-registry-gifts-bulk-form-action">Bulk action</label>
                    <select id="eim-registry-gifts-bulk-form-action" name="bulk_action">
                        <option value="">Bulk actions</option>
                        <option value="add_category">Add category</option>
                        <option value="remove_category">Remove category</option>
                        <option value="clear_categories">Clear categories</option>
                    </select>
                    <label class="screen-reader-text" for="eim-registry-gifts-bulk-category">Category</label>
                    <select id="eim-registry-gifts-bulk-category" name="bulk_category_id">
                        <option value="0">— Category —</option>
                        <?php foreach ($this->registry->categoryLibrary() as $cat): ?>
                            <option value="<?= esc_attr($cat['id']); ?>"><?= esc_html($cat['label']); ?></option>
                        <?php endforeach; ?>
                    </select>
                    <button type="submit" class="button">Apply</button>
                    <a class="description" href="<?= esc_url(AdminMenu::tabUrl(AdminMenu::TAB_CATEGORIES)); ?>">Manage categories</a>
                </form>
            <?php endif; ?>

            <table id="eim-registry-gifts-table" class="wp-list-table widefat fixed striped" style="margin-top:8px;"
                   data-integration-id="<?= esc_attr($integration['id']); ?>"
                   data-sort="<?= esc_attr($s); ?>" data-order="<?= esc_attr($o); ?>" data-total="<?= esc_attr(count($all)); ?>">
                <thead>
                    <tr>
                        <?= $this->renderLeadingHeaderCells('registry-gifts'); ?>
                        <th style="width:24%;"><?= $this->sortLink('Gift', 'title', AdminMenu::PAGE_EVENTS_MANAGER, $s, $o, $q, $sortArgs); ?></th>
                        <th style="width:9%;"><?= $this->sortLink('Retailer', 'retailer', AdminMenu::PAGE_EVENTS_MANAGER, $s, $o, $q, $sortArgs); ?></th>
                        <th style="width:8%;"><?= $this->sortLink('Price', 'price', AdminMenu::PAGE_EVENTS_MANAGER, $s, $o, $q, $sortArgs); ?></th>
                        <th style="width:7%;"><?= $this->sortLink('Requested', 'desired', AdminMenu::PAGE_EVENTS_MANAGER, $s, $o, $q, $sortArgs); ?></th>
                        <th style="width:7%;"><?= $this->sortLink('Purchased', 'received', AdminMenu::PAGE_EVENTS_MANAGER, $s, $o, $q, $sortArgs); ?></th>
                        <th style="width:7%;"><?= $this->sortLink('Remaining', 'remaining', AdminMenu::PAGE_EVENTS_MANAGER, $s, $o, $q, $sortArgs); ?></th>
                        <th style="width:11%;"><?= $this->sortLink('Status', 'status', AdminMenu::PAGE_EVENTS_MANAGER, $s, $o, $q, $sortArgs); ?></th>
                        <th style="width:11%;"><?= $this->sortLink('Categories', 'categories', AdminMenu::PAGE_EVENTS_MANAGER, $s, $o, $q, $sortArgs); ?></th>
                        <th style="width:9%;">Actions</th>
                    </tr>
                </thead>
                <tbody id="eim-registry-gifts-table-body">
                    <?php if ($total === 0): ?>
                        <tr class="eim-no-results"><td colspan="100"><?= esc_html($this->registry->store()->snapshot($integration) === null
                            ? 'Nothing has been imported yet. Use "Sync now", or wait for the next scheduled sync.'
                            : 'The last successful sync found no products on this registry.'); ?></td></tr>
                    <?php else: ?>
                        <?php $this->renderItemRows($integration, $rows, $filtered); ?>
                    <?php endif; ?>
                </tbody>
            </table>
            <?php $this->renderPaginationBar('eim-registry-gift-search'); ?>
        </div>
        <?php
    }

    /** @param array<int, array<string,mixed>> $rows */
    private function renderItemRows(array $integration, array $rows, bool $filtered, int $offset = 0): void
    {
        if ($rows === []) {
            echo $this->renderNoResultsRow($filtered ? 'No results found based upon search criteria.' : 'No products found.');
            return;
        }

        foreach ($rows as $i => $row) {
            $editUrl = self::url(['action' => 'edit_gift', 'id' => $integration['id'], 'gift_id' => $row['gift_id']]);
            ?>
            <tr>
                <?= $this->renderLeadingCells('eim-registry-gifts-bulk-form', 'registry-gifts', $row['gift_id'], $row['title'], $offset + $i + 1); ?>
                <td>
                    <div class="eim-registry-gift">
                        <?php if ($row['image_url'] !== ''): ?>
                            <img src="<?= esc_url($row['image_url']); ?>" alt="" loading="lazy" referrerpolicy="no-referrer" class="eim-registry-gift-thumb">
                        <?php else: ?>
                            <span class="eim-registry-gift-thumb eim-registry-gift-thumb-empty" aria-hidden="true">—</span>
                        <?php endif; ?>
                        <div>
                            <strong><a href="<?= esc_url($editUrl); ?>"><?= esc_html($row['title']); ?></a></strong>
                            <?php if ($row['description'] !== ''): ?>
                                <br><span class="description"><?= esc_html(wp_trim_words($row['description'], 12)); ?></span>
                            <?php endif; ?>
                            <?php if ($row['notes'] !== ''): ?>
                                <br><span class="description">Registrant note: <?= esc_html(wp_trim_words($row['notes'], 12)); ?></span>
                            <?php endif; ?>
                            <?php if ($row['color'] !== '' || $row['size'] !== ''): ?>
                                <br><span class="description"><?= esc_html(implode(' · ', array_filter([$row['color'], $row['size']]))); ?></span>
                            <?php endif; ?>
                        </div>
                    </div>
                </td>
                <td><?= $row['retailer'] !== '' ? esc_html($row['retailer']) : '<span style="color:#999;">—</span>'; ?></td>
                <td>
                    <?php if ($row['formatted_price'] === ''): ?>
                        <span class="description">Unknown</span>
                    <?php else: ?>
                        <?= esc_html($row['formatted_price']); ?>
                        <?php if ($row['formatted_regular_price'] !== ''): ?><br><span class="description">was <s><?= esc_html($row['formatted_regular_price']); ?></s></span><?php endif; ?>
                    <?php endif; ?>
                </td>
                <td><?= esc_html((string) $row['desired']); ?></td>
                <td><?= esc_html((string) $row['received']); ?></td>
                <td><?= esc_html((string) $row['remaining']); ?></td>
                <td><?= $this->giftStatusMarkup($row); ?></td>
                <td>
                    <?php foreach ($row['categories'] as $cat): ?>
                        <span class="eim-cat-chip"><?= esc_html($cat['label']); ?></span>
                    <?php endforeach; ?>
                    <?php if ($row['categories'] === []): ?><span class="description">Uncategorized</span><?php endif; ?>
                </td>
                <td>
                    <a href="<?= esc_url($editUrl); ?>">Edit details</a>
                    <?php $link = $row['gift_url'] !== '' ? $row['gift_url'] : $row['purchase_url']; ?>
                    <?php if ($link !== ''): ?>
                        | <a href="<?= esc_url($link); ?>" target="_blank" rel="noopener noreferrer">Open on MyRegistry<span class="screen-reader-text"> (opens in a new tab)</span></a>
                    <?php endif; ?>
                </td>
            </tr>
            <?php
        }
    }

    private function renderGiftForm(?array $integration, int $giftId): void
    {
        $row = null;
        if ($integration !== null) {
            foreach ($this->registry->adminItems($integration) as $candidate) {
                if ($candidate['gift_id'] === $giftId) {
                    $row = $candidate;
                    break;
                }
            }
        }

        if ($integration === null || $row === null) {
            $this->renderError('That product is not in the integration\'s last successful sync.', $integration ? self::url(['action' => 'items', 'id' => $integration['id']]) : self::url());
            return;
        }

        $selected = array_map(static fn(array $c): array => ['id' => $c['id'], 'name' => $c['name'], 'parent_name' => null, 'label' => $c['label']], $row['categories']);
        $back     = self::url(['action' => 'items', 'id' => $integration['id']]);
        ?>
        <div class="wrap">
            <h1><?= esc_html('Edit display details: ' . $row['title']); ?></h1>
            <a href="<?= esc_url($back); ?>">← Back to <?= esc_html($integration['name']); ?></a>
            <hr class="wp-header-end">

            <div class="eim-registry-gift-summary">
                <?php if ($row['image_url'] !== ''): ?>
                    <img src="<?= esc_url($row['image_url']); ?>" alt="" referrerpolicy="no-referrer">
                <?php endif; ?>
                <dl>
                    <dt>From MyRegistry (read-only)</dt>
                    <dd><?= esc_html(implode(' · ', array_filter([
                        $row['retailer'],
                        $row['formatted_price'] !== '' ? $row['formatted_price'] : 'Price unknown',
                        sprintf('%d requested, %d purchased, %d remaining', $row['desired'], $row['received'], $row['remaining']),
                        self::STATUS_LABELS[$row['status']] ?? $row['status'],
                    ]))); ?></dd>
                    <?php if ($row['notes'] !== ''): ?>
                        <dt>Registrant note</dt>
                        <dd><?= esc_html($row['notes']); ?></dd>
                    <?php endif; ?>
                </dl>
            </div>

            <form method="post" action="<?= esc_url(self::url()); ?>">
                <?php wp_nonce_field('eim_save_registry_gift_meta_' . $integration['id'] . '_' . $giftId); ?>
                <input type="hidden" name="eim_action" value="save_registry_gift_meta">
                <input type="hidden" name="integration_id" value="<?= esc_attr($integration['id']); ?>">
                <input type="hidden" name="gift_id" value="<?= esc_attr($giftId); ?>">

                <table class="form-table" role="presentation">
                    <tr>
                        <th scope="row"><label for="eim_rg_description">Description</label></th>
                        <td>
                            <textarea id="eim_rg_description" name="description" class="large-text" rows="3" maxlength="<?= (int) \EventsInviteManager\Services\Registry\RegistryStore::DESCRIPTION_MAX; ?>"><?= esc_textarea($row['description']); ?></textarea>
                            <p class="description">Optional short description shown on the guest gift card. MyRegistry doesn't provide product descriptions, so leave it blank to show none.</p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row">Categories</th>
                        <td>
                            <?php $this->renderCategoryPicker('eim-registry-gift-cat-picker', $selected, wp_create_nonce('eim_suggest_categories_nonce')); ?>
                            <p class="description" style="margin-top:6px;">Used by the guest category filter. Kept across syncs.</p>
                        </td>
                    </tr>
                </table>

                <?php submit_button('Save Details'); ?>
            </form>
        </div>
        <?php
    }

    /** @param array<string,mixed> $status From RegistrySyncService::displayStatus(). */
    public function renderStatusPanel(array $integration, array $status): void
    {
        $snapshot  = $this->registry->store()->snapshot($integration);
        $freshness = $this->registry->freshness($integration, $snapshot);
        $totals    = $snapshot['totals'] ?? null;
        $error     = $status['last_error'];
        $cooldown  = $this->sync->cooldownRemaining($integration['id']);
        ?>
        <div class="eim-registry-status-panel">
            <div class="eim-registry-status-head">
                <?= $this->statusBadge($integration, $status, $freshness); ?>
                <?php $this->renderSyncButton($integration, false, $cooldown); ?>
                <?php $this->renderToggleButton($integration, false); ?>
            </div>
            <dl class="eim-registry-status-grid">
                <div><dt>Registry</dt><dd><a href="<?= esc_url($integration['registry_url']); ?>" target="_blank" rel="noopener noreferrer"><?= esc_html((string) $integration['registry_id']); ?></a></dd></div>
                <div><dt>Events</dt><dd><?= $this->eventTags($integration['event_ids']); ?></dd></div>
                <div><dt>Last attempt</dt><dd><?= $this->timeCell((int) $status['last_attempt_at']); ?><?= $status['last_trigger'] !== '' ? ' <span class="description">(' . esc_html($status['last_trigger']) . ')</span>' : ''; ?></dd></div>
                <div><dt>Last successful sync</dt><dd><?= $this->timeCell((int) $status['last_success_at']); ?></dd></div>
                <div><dt>Next scheduled attempt</dt><dd><?= $integration['enabled'] ? $this->timeCell((int) ($status['next_run_at'] ?? 0), true) : 'Disabled'; ?></dd></div>
                <div><dt>Snapshot age</dt><dd><?= $freshness['age_seconds'] === null ? '—' : esc_html(human_time_diff((int) $freshness['synced_at'], time()) . ($freshness['state'] === 'stale' ? ' (stale)' : '')); ?></dd></div>
                <?php if ($totals !== null): ?>
                    <div><dt>Products</dt><dd><?= esc_html(sprintf(
                        '%d total: %d available, %d partially purchased, %d fully purchased, %d unavailable, %d need review',
                        $totals['products'], $totals['products_available'], $totals['products_partially_purchased'],
                        $totals['products_fully_purchased'], $totals['products_unavailable'], $totals['products_needs_review']
                    )); ?></dd></div>
                    <div><dt>Units</dt><dd><?= esc_html(sprintf('%d requested, %d purchased, %d still needed', $totals['units_requested'], $totals['units_purchased'], $totals['units_remaining'])); ?></dd></div>
                <?php endif; ?>
                <?php if (is_array($status['last_changes'] ?? null)): ?>
                    <div><dt>Last sync changes</dt><dd><?= esc_html(sprintf('%d added, %d removed, %d changed', $status['last_changes']['added'], $status['last_changes']['removed'], $status['last_changes']['changed'])); ?></dd></div>
                <?php endif; ?>
            </dl>
            <?php if (is_array($error) && $status['state'] !== 'success'): ?>
                <div class="notice notice-error inline"><p>
                    <strong>Last attempt failed</strong> (<?= esc_html($error['code']); ?><?= !empty($error['http_status']) ? ', HTTP ' . (int) $error['http_status'] : ''; ?>): <?= esc_html($error['message']); ?>
                    <?php if ((int) $status['consecutive_failures'] > 1): ?><br><?= esc_html(sprintf('%d failures in a row.', $status['consecutive_failures'])); ?><?php endif; ?>
                    <?php if ((int) $status['next_retry_at'] > 0): ?><br>Retrying <?= $this->timeCell((int) $status['next_retry_at'], true); ?>.<?php endif; ?>
                    <?php if ($snapshot !== null): ?><br>Guests still see the last successful snapshot.<?php endif; ?>
                </p></div>
            <?php endif; ?>
            <?php foreach ((array) $status['warnings'] as $warning): ?>
                <div class="notice notice-warning inline"><p><?= esc_html((string) $warning); ?></p></div>
            <?php endforeach; ?>
        </div>
        <?php
    }

    // =========================================================================
    // Event Gifts & Registry tab
    // =========================================================================

    /** The "External registries" section on an event's Gifts & Registry tab. */
    public function renderEventSection(Event $event): void
    {
        $all          = $this->settings->all();
        $assigned     = array_keys($this->settings->assignedToEvent($event->id));
        $includeLocal = $this->settings->includeLocalSetting($event->id);
        $hasEnabled   = $this->settings->enabledForEvent($event->id) !== [];
        ?>
        <div class="eim-event-registry-sources">
            <h3>External registries (MyRegistry)</h3>
            <?php if ($all === []): ?>
                <p class="description">No MyRegistry integrations yet. <a href="<?= esc_url(self::url(['action' => 'add'])); ?>">Add one under Gifts &amp; Registry → API Integrations.</a></p>
            <?php else: ?>
                <form method="post" action="<?= esc_url(AdminMenu::tabUrl(AdminMenu::TAB_EVENTS)); ?>">
                    <?php wp_nonce_field('eim_save_event_registry_sources_' . $event->id); ?>
                    <input type="hidden" name="eim_action" value="save_event_registry_sources">
                    <input type="hidden" name="event_id" value="<?= esc_attr($event->id); ?>">
                    <fieldset>
                        <legend class="screen-reader-text">MyRegistry integrations for this event</legend>
                        <?php foreach ($all as $integration): ?>
                            <?php $status = $this->sync->displayStatus($integration['id']); ?>
                            <label class="eim-event-registry-option">
                                <input type="checkbox" name="registry_integration_ids[]" value="<?= esc_attr($integration['id']); ?>" <?= checked(in_array($integration['id'], $assigned, true), true, false); ?>>
                                <strong><?= esc_html($integration['name']); ?></strong>
                                <span class="description">(registry <?= esc_html((string) $integration['registry_id']); ?>)</span>
                                <?= $this->statusBadge($integration, $status, $this->registry->freshness($integration)); ?>
                                <a href="<?= esc_url(self::url(['action' => 'items', 'id' => $integration['id']])); ?>">View items</a>
                            </label>
                        <?php endforeach; ?>
                    </fieldset>
                    <p>
                        <label>
                            <input type="checkbox" name="include_local_gifts" value="1" <?= checked($includeLocal, true, false); ?>>
                            Also show this event's local gifts (below) to guests when a MyRegistry integration is assigned
                        </label>
                    </p>
                    <p class="description">
                        <?php if ($hasEnabled && !$includeLocal): ?>
                            Guests currently see only MyRegistry gifts for this event; the local gifts below are hidden so products aren't listed twice.
                        <?php elseif ($hasEnabled): ?>
                            Guests currently see MyRegistry gifts and the local gifts below.
                        <?php else: ?>
                            With no enabled integration assigned, guests see the local gifts below as usual.
                        <?php endif; ?>
                    </p>
                    <?php submit_button('Save External Registries', 'secondary', 'submit', false); ?>
                </form>
            <?php endif; ?>
        </div>
        <?php
    }

    // =========================================================================
    // Helpers
    // =========================================================================

    /** @return array<int, array<string,mixed>> */
    private function integrationRows(string $query, string $field, string $sort, string $order): array
    {
        $rows   = [];
        $needle = mb_strtolower(trim($query));

        foreach ($this->settings->all() as $integration) {
            $status    = $this->sync->displayStatus($integration['id']);
            $snapshot  = $this->registry->store()->snapshot($integration);
            $freshness = $this->registry->freshness($integration, $snapshot);
            $events    = $this->eventNames($integration['event_ids']);
            $row       = [
                'integration'  => $integration,
                'status'       => $status,
                'freshness'    => $freshness,
                'totals'       => $snapshot['totals'] ?? null,
                'events'       => $events,
                'status_label' => $this->statusLabel($integration, $status, $freshness),
            ];

            if ($needle !== '') {
                $haystacks = match ($field) {
                    'name'        => [$integration['name']],
                    'registry_id' => [(string) $integration['registry_id']],
                    'events'      => $events,
                    'status'      => [$row['status_label']],
                    default       => [$integration['name'], (string) $integration['registry_id'], $row['status_label'], ...$events],
                };
                if (!array_filter($haystacks, static fn(string $h): bool => str_contains(mb_strtolower($h), $needle))) {
                    continue;
                }
            }

            $rows[] = $row;
        }

        $mul = $order === 'desc' ? -1 : 1;
        usort($rows, static function (array $a, array $b) use ($sort, $mul): int {
            $cmp = match ($sort) {
                'registry_id'  => $a['integration']['registry_id'] <=> $b['integration']['registry_id'],
                'events'       => strnatcasecmp(implode(', ', $a['events']), implode(', ', $b['events'])),
                'status'       => strcmp($a['status_label'], $b['status_label']),
                'last_success' => (int) $a['status']['last_success_at'] <=> (int) $b['status']['last_success_at'],
                'next_run'     => (int) ($a['status']['next_run_at'] ?? PHP_INT_MAX) <=> (int) ($b['status']['next_run_at'] ?? PHP_INT_MAX),
                'products'     => (int) ($a['totals']['products'] ?? -1) <=> (int) ($b['totals']['products'] ?? -1),
                default        => strnatcasecmp($a['integration']['name'], $b['integration']['name']),
            };

            return ($cmp !== 0 ? $cmp : $a['integration']['id'] <=> $b['integration']['id']) * $mul;
        });

        return $rows;
    }

    /** @return array{query: string, field: string, status: string, category: string, retailer: string, sort: string, order: string} */
    private function itemArgs(array $source): array
    {
        $status   = sanitize_key($source['status'] ?? '');
        $category = sanitize_key($source['category'] ?? '');
        $sort     = sanitize_key($source['sort'] ?? 'position');
        $field    = sanitize_key($source['field'] ?? '');

        return [
            'query'    => sanitize_text_field(wp_unslash($source['query'] ?? $source['s'] ?? '')),
            'field'    => in_array($field, ['title', 'retailer', 'description', 'notes'], true) ? $field : '',
            'status'   => isset(self::STATUS_LABELS[$status]) ? $status : '',
            'category' => $category === 'uncategorized' || ctype_digit($category) ? $category : '',
            'retailer' => sanitize_text_field(wp_unslash($source['retailer'] ?? '')),
            'sort'     => in_array($sort, RegistryService::ADMIN_SORTS, true) ? $sort : 'position',
            'order'    => $this->sanitizeSortOrder((string) ($source['order'] ?? 'asc')),
        ];
    }

    private function statusLabel(array $integration, array $status, array $freshness): string
    {
        if (!$integration['enabled']) {
            return 'Disabled';
        }

        return match ($status['state']) {
            'queued'         => 'Sync queued',
            'queued_waiting' => 'Queued, waiting for WP-Cron',
            'running'        => 'Syncing…',
            'interrupted'    => 'Last sync interrupted',
            'error'          => $freshness['state'] === 'unavailable' ? 'Failed, nothing imported' : 'Last sync failed',
            'success'        => $freshness['state'] === 'stale' ? 'Synced (stale)' : 'Synced',
            default          => 'Not synced yet',
        };
    }

    private function statusBadge(array $integration, array $status, array $freshness): string
    {
        $label = $this->statusLabel($integration, $status, $freshness);
        $tone  = match (true) {
            !$integration['enabled']                           => 'muted',
            in_array($status['state'], ['error', 'interrupted'], true) => 'error',
            $freshness['state'] === 'stale'                    => 'warning',
            $status['state'] === 'success'                     => 'ok',
            default                                            => 'info',
        };

        return '<span class="eim-registry-badge eim-registry-badge-' . esc_attr($tone) . '">' . esc_html($label) . '</span>';
    }

    private function giftStatusMarkup(array $row): string
    {
        $tone = match ($row['status']) {
            RegistryNormalizer::STATUS_AVAILABLE    => 'ok',
            RegistryNormalizer::STATUS_PARTIAL      => 'info',
            RegistryNormalizer::STATUS_NEEDS_REVIEW => 'error',
            default                                 => 'muted',
        };
        $html = '<span class="eim-registry-badge eim-registry-badge-' . esc_attr($tone) . '">' . esc_html(self::STATUS_LABELS[$row['status']] ?? $row['status']) . '</span>';

        if ($row['issues'] !== []) {
            $html .= '<br><span class="description">' . esc_html(implode('; ', array_map(static fn(string $i): string => self::ISSUE_LABELS[$i] ?? $i, $row['issues']))) . '</span>';
        }
        if (in_array($row['status'], RegistryService::GUEST_STATUSES, true)) {
            $html .= '<br><span class="description">Shown to guests</span>';
        }

        return $html;
    }

    private function renderSyncButton(array $integration, bool $compact, int $cooldown = 0): void
    {
        if (!$integration['enabled']) {
            return;
        }
        ?>
        <form method="post" action="<?= esc_url(self::url()); ?>" class="eim-inline-form">
            <?php wp_nonce_field('eim_sync_registry_integration_' . $integration['id']); ?>
            <input type="hidden" name="eim_action" value="sync_registry_integration">
            <input type="hidden" name="integration_id" value="<?= esc_attr($integration['id']); ?>">
            <input type="hidden" name="return" value="<?= $compact ? 'list' : 'items'; ?>">
            <button type="submit" class="<?= $compact ? 'button-link' : 'button button-primary'; ?>"<?= $cooldown > 0 ? ' title="' . esc_attr(sprintf('Available again in %d seconds', $cooldown)) . '"' : ''; ?>>Sync now</button>
        </form><?= $compact ? ' | ' : ''; ?>
        <?php
    }

    private function renderToggleButton(array $integration, bool $compact): void
    {
        ?>
        <form method="post" action="<?= esc_url(self::url()); ?>" class="eim-inline-form">
            <?php wp_nonce_field('eim_toggle_registry_integration_' . $integration['id']); ?>
            <input type="hidden" name="eim_action" value="toggle_registry_integration">
            <input type="hidden" name="integration_id" value="<?= esc_attr($integration['id']); ?>">
            <input type="hidden" name="enable" value="<?= $integration['enabled'] ? '0' : '1'; ?>">
            <input type="hidden" name="return" value="<?= $compact ? 'list' : 'items'; ?>">
            <button type="submit" class="<?= $compact ? 'button-link' : 'button'; ?>"><?= $integration['enabled'] ? 'Disable' : 'Enable'; ?></button>
        </form>
        <?php
    }

    /** @return array<string,mixed> Where a sync/toggle action returns to. */
    private function returnParams(int $id): array
    {
        return sanitize_key($_POST['return'] ?? '') === 'items' ? ['action' => 'items', 'id' => $id] : [];
    }

    private function timeCell(int $timestamp, bool $future = false): string
    {
        if ($timestamp <= 0) {
            return '<span style="color:#999;">—</span>';
        }

        $format   = get_option('date_format', 'M j, Y') . ' ' . get_option('time_format', 'g:i a');
        $relative = $timestamp > time()
            ? 'in ' . human_time_diff(time(), $timestamp)
            : ($future ? 'due now' : human_time_diff($timestamp, time()) . ' ago');

        return sprintf('<time datetime="%s" title="%s">%s</time>', esc_attr(gmdate('c', $timestamp)), esc_attr((string) wp_date($format, $timestamp)), esc_html($relative));
    }

    /** @param int[] $eventIds */
    private function eventTags(array $eventIds): string
    {
        $html = '';
        foreach ($eventIds as $eventId) {
            $event = Event::find($eventId);
            if ($event !== null) {
                $html .= sprintf('<a class="eim-event-tag" href="%s" style="font-size:11px;margin-right:3px;">%s</a>', esc_url(AdminMenu::tabUrl(AdminMenu::TAB_EVENTS, ['action' => 'edit', 'id' => $event->id]) . '#eim-etab-gifts'), esc_html($event->name));
            }
        }

        return $html !== '' ? '<span class="eim-tag-list">' . $html . '</span>' : '<span style="color:#999;font-size:12px;">None</span>';
    }

    /** @param int[] $eventIds @return string[] */
    private function eventNames(array $eventIds): array
    {
        $names = [];
        foreach ($eventIds as $eventId) {
            $event = Event::find($eventId);
            if ($event !== null) {
                $names[] = $event->name;
            }
        }

        return $names;
    }

    /** @param int[] $eventIds @return array<int, array<string,mixed>> */
    private function eventPickerData(array $eventIds): array
    {
        $format = (string) get_option('date_format', 'M j, Y');
        $label  = static function (?string $utc, string $tz) use ($format): string {
            if (!$utc) {
                return '';
            }
            $dt = new \DateTime($utc, new \DateTimeZone('UTC'));
            try {
                if ($tz !== '') {
                    $dt->setTimezone(new \DateTimeZone($tz));
                }
            } catch (\Throwable) {
            }

            return $dt->format($format . ', g:i A');
        };

        $out = [];
        foreach ($eventIds as $eventId) {
            $event = Event::find($eventId);
            if ($event === null) {
                continue;
            }
            $out[] = [
                'id'          => $event->id,
                'name'        => $event->name,
                'start_label' => $label($event->startDatetime, $event->timezone),
                'end_label'   => $label($event->endDatetime, $event->timezone),
                'start_raw'   => $event->startDatetime ?? '',
                'end_raw'     => $event->endDatetime ?? '',
            ];
        }

        return $out;
    }

    private function snapshotHasGift(array $integration, int $giftId): bool
    {
        $snapshot = $this->registry->store()->snapshot($integration);

        return $giftId > 0 && $snapshot !== null && in_array($giftId, array_column($snapshot['gifts'], 'gift_id'), true);
    }

    /** @return int[] Existing category IDs only. */
    private function validCategoryIds(array $ids): array
    {
        $library = $this->registry->categoryLibrary();

        return array_values(array_filter(array_unique(array_map('intval', $ids)), static fn(int $id): bool => isset($library[$id])));
    }

    private function sanitizeIntegrationSort(string $sort): string
    {
        return in_array($sort, ['name', 'registry_id', 'events', 'status', 'last_success', 'next_run', 'products'], true) ? $sort : 'name';
    }

    private function sanitizeIntegrationField(string $field): string
    {
        return in_array($field, ['name', 'registry_id', 'events', 'status'], true) ? $field : '';
    }

    /** @param array<string, mixed> $params */
    private function redirect(array $params): never
    {
        wp_safe_redirect(self::url(array_filter($params, static fn($v): bool => $v !== null)));
        exit;
    }
}
