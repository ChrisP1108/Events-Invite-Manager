<?php

/**
 * Integration test bootstrap: loads WordPress against a SEPARATE test
 * database so tests can write freely.
 *
 *   EIM_TEST_DB=local_eim_test EIM_TEST_DB_HOST=127.0.0.1:10009 php tests/run.php
 *
 * Create the test database as a copy of the site's (tests only add their own
 * uniquely named fixtures and clean them up, but never point this at real data):
 *
 *   mysqldump local | mysql local_eim_test
 *
 * The bootstrap refuses to run unless the database name contains "test".
 */

declare(strict_types=1);

$testDb = getenv('EIM_TEST_DB') ?: '';

if ($testDb === '' || !str_contains($testDb, 'test')) {
    fwrite(STDERR, "Refusing to run: set EIM_TEST_DB to a dedicated test database (its name must contain \"test\").\n");
    exit(2);
}

define('DB_NAME', $testDb);
define('DB_HOST', getenv('EIM_TEST_DB_HOST') ?: '127.0.0.1');
define('WP_USE_THEMES', false);

// wp-config.php defines DB_NAME/DB_HOST again; keep ours and silence only that warning.
set_error_handler(static function (int $errno, string $message): bool {
    return $errno === E_WARNING && str_contains($message, 'already defined');
});

$_SERVER['HTTP_HOST']   = $_SERVER['HTTP_HOST'] ?? 'eim-tests.invalid';
$_SERVER['REQUEST_URI'] = $_SERVER['REQUEST_URI'] ?? '/';

$wpLoad = dirname(__DIR__, 4) . '/wp-load.php';
require $wpLoad;

restore_error_handler();

global $wpdb;
if ($wpdb->dbname !== $testDb) {
    fwrite(STDERR, "Refusing to run: WordPress connected to {$wpdb->dbname}, not {$testDb}.\n");
    exit(2);
}

require __DIR__ . '/TestCase.php';
require __DIR__ . '/Fixtures.php';
