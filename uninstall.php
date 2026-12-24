<?php

/**
 * Uninstall: removes only the data owned by the MyRegistry integrations
 * (options named eim_registry_*: configuration, event settings, snapshots,
 * sync status, gift descriptions/categories, sync leases) and their cron
 * events. Events, invitations, RSVPs, local gifts and every other EIM table
 * or option are left untouched, as before this file existed.
 */

if (!defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}

if (version_compare(PHP_VERSION, '8.1', '<')) {
    return;
}

require_once __DIR__ . '/vendor/autoload.php';

EventsInviteManager\Services\Registry\RegistryScheduler::clearAll();
EventsInviteManager\Services\Registry\RegistryStore::deleteAllOwnedData();
