<?php

/**
 * One competing worker for RegistryLockConcurrencyTest, run as its own PHP
 * process against the test database (tests/bootstrap.php refuses anything
 * else).
 *
 *   php lock-worker.php <key> <start-at-microtime> <hold-ms> <mode>
 *
 * mode "lease": waits until the start time, tries to acquire the lease, holds
 * it for hold-ms, releases it, and prints {"got": bool, "gen": int|null}.
 * mode "write": also tries a guarded write of its own generation while holding.
 */

declare(strict_types=1);

require dirname(__DIR__) . '/bootstrap.php';

use EventsInviteManager\Services\Registry\RegistrySyncLock;

[$script, $key, $startAt, $holdMs, $mode] = $argv + [null, 'concurrency', '0', '0', 'lease'];

while (microtime(true) < (float) $startAt) {
    usleep(500);
}

$lock  = new RegistrySyncLock();
$lease = $lock->acquire($key, 30);
$wrote = null;

if ($lease !== null) {
    if ($mode === 'write') {
        $wrote = $lock->guardedWrite($lease, 'eim_registry_concurrency_target', ['writer' => getmypid()]);
    }
    usleep(((int) $holdMs) * 1000);
    $lock->release($lease);
}

echo json_encode(['got' => $lease !== null, 'gen' => $lease['gen'] ?? null, 'wrote' => $wrote]);
