<?php

declare(strict_types=1);

namespace EventsInviteManager\Tests;

use EventsInviteManager\Services\Registry\RegistrySyncLock;

require_once __DIR__ . '/RegistryTestCase.php';

/**
 * The sync lease under genuine concurrency: separate PHP processes (each its
 * own database connection) race for the same lease at the same instant.
 */
final class RegistryLockConcurrencyTest extends RegistryTestCase
{
    private const WORKERS = 8;

    public function testOnlyOneWorkerGetsAFreshLease(): void
    {
        $results = $this->race('race-fresh', 1500, 'write');
        $winners = array_values(array_filter($results, static fn(array $r): bool => $r['got']));

        $this->assertSame(self::WORKERS, count($results), 'every worker reported');
        $this->assertSame(1, count($winners), 'exactly one lease: ' . wp_json_encode($results));
        $this->assertSame(true, $winners[0]['wrote']);
        $this->assertFalse((new RegistrySyncLock())->isHeld('race-fresh'), 'released');
    }

    public function testOnlyOneWorkerTakesOverAnExpiredLease(): void
    {
        global $wpdb;

        // A crashed worker's lease, long expired.
        $wpdb->query($wpdb->prepare(
            "INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'off')",
            RegistrySyncLock::PREFIX . 'race-expired',
            wp_json_encode(['owner' => 'crashed', 'expires' => time() - 600, 'gen' => 41])
        ));
        RegistrySyncLock::flushCache(RegistrySyncLock::PREFIX . 'race-expired');

        $results = $this->race('race-expired', 1500, 'lease');
        $winners = array_values(array_filter($results, static fn(array $r): bool => $r['got']));

        $this->assertSame(self::WORKERS, count($results));
        $this->assertSame(1, count($winners), 'exactly one takeover: ' . wp_json_encode($results));
        $this->assertSame(42, $winners[0]['gen']);
    }

    /**
     * Starts every worker, has them all try at the same moment, and collects their answers.
     *
     * @return array<int, array{got: bool, gen: ?int, wrote: ?bool}>
     */
    private function race(string $key, int $holdMs, string $mode): array
    {
        $startAt = microtime(true) + 2.5; // time for every process to boot WordPress
        $env     = array_merge(getenv(), ['EIM_TEST_DB' => DB_NAME, 'EIM_TEST_DB_HOST' => DB_HOST]);
        $socket  = (string) ini_get('mysqli.default_socket');
        $procs   = [];

        for ($i = 0; $i < self::WORKERS; $i++) {
            $command = [PHP_BINARY];
            if ($socket !== '') {
                $command[] = '-d';
                $command[] = 'mysqli.default_socket=' . $socket;
            }
            array_push($command, __DIR__ . '/support/lock-worker.php', $key, sprintf('%.6F', $startAt), (string) $holdMs, $mode);

            $proc = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $env);
            $this->assertTrue(is_resource($proc), 'worker started');
            $procs[] = [$proc, $pipes];
        }

        $results = [];
        foreach ($procs as [$proc, $pipes]) {
            $out = stream_get_contents($pipes[1]);
            $err = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            proc_close($proc);

            $decoded = json_decode(trim((string) $out), true);
            if (!is_array($decoded)) {
                throw new AssertionFailed('worker output: ' . $out . ' ' . $err);
            }
            $results[] = $decoded;
        }

        (new RegistrySyncLock())->forget($key);

        return $results;
    }
}
