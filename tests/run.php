<?php

/**
 * Runs the plugin's integration tests against a dedicated test database.
 *
 *   EIM_TEST_DB=local_eim_test EIM_TEST_DB_HOST=127.0.0.1:10009 [EIM_SOURCE_DB=local] php tests/run.php [filter]
 *
 * See tests/bootstrap.php. Exit code 0 when every test passes.
 */

declare(strict_types=1);

require __DIR__ . '/bootstrap.php';

$filter = $argv[1] ?? '';
$files  = glob(__DIR__ . '/*Test.php') ?: [];
$passed = 0;
$failed = 0;
$assertions = 0;

foreach ($files as $file) {
    require_once $file;
    $class = 'EventsInviteManager\\Tests\\' . basename($file, '.php');

    foreach (get_class_methods($class) as $method) {
        if (!str_starts_with($method, 'test') || ($filter !== '' && !str_contains($class . '::' . $method, $filter))) {
            continue;
        }

        $test = new $class();
        $name = basename($file, '.php') . '::' . $method;

        try {
            $test->setUp();
            $test->{$method}();
            $passed++;
            echo "  ✔ {$name}\n";
        } catch (\Throwable $e) {
            $failed++;
            echo "  ✘ {$name}\n      " . get_class($e) . ': ' . $e->getMessage() . "\n      at " . $e->getFile() . ':' . $e->getLine() . "\n";
        } finally {
            try {
                $test->tearDown();
            } catch (\Throwable $e) {
                echo "      (cleanup failed: {$e->getMessage()})\n";
            }
            $assertions += $test->assertions;
        }
    }
}

echo "\n{$passed} passed, {$failed} failed, {$assertions} assertions\n";
exit($failed > 0 ? 1 : 0);
