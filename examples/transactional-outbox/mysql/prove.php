<?php

declare(strict_types=1);

namespace Mammu\Examples\TransactionalOutbox\Mysql;

use Mammu\Examples\TransactionalOutbox\Workflow;
use Mammu\Foundation\ConfigRepository;
use Mammu\Queue\Config;
use Mammu\Queue\Connection;
use Mammu\Queue\Installer;
use Mammu\Queue\MySQLStore;
use Mammu\Queue\Outbox;
use Mammu\Queue\OutboxInstaller;
use Mammu\Queue\OutboxRelay;
use Mammu\Queue\Worker;
use PDO;
use RuntimeException;
use Symfony\Component\Cache\Adapter\FilesystemAdapter;
use Symfony\Component\Cache\Psr16Cache;

require_once __DIR__ . '/../../../vendor/autoload.php';

function verify(bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
    echo 'PASS: ' . $message . PHP_EOL;
}

if (($argv[1] ?? '') === 'worker') {
    $repository = new ConfigRepository(require __DIR__ . '/bootstrap.php');
    $config = Config::fromRepository($repository);
    $store = new MySQLStore(Connection::fromRepository($repository));
    $worker = new Worker($store, __DIR__ . '/bootstrap.php', $config);
    $worker->run(maxJobs: 2, maxSeconds: 15);
    return;
}

$database = 'mammu_proof_' . bin2hex(random_bytes(8));
$cacheDirectory = sys_get_temp_dir() . '/' . $database;
if (!mkdir($cacheDirectory, 0700)) {
    throw new RuntimeException('Cannot create isolated cache directory.');
}
putenv('MAMMU_PROOF_DATABASE=' . $database);
putenv('MAMMU_PROOF_CACHE=' . $cacheDirectory);
$admin = new PDO('mysql:host=127.0.0.1;port=33384;charset=utf8mb4', 'root', '', [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
]);
$admin->exec('CREATE DATABASE `' . $database . '`');
$children = [];
try {
    $repository = new ConfigRepository(require __DIR__ . '/bootstrap.php');
    $dbConfigs = $repository->get('db');
    $config = Config::fromRepository($repository);
    (new Installer($config, $dbConfigs))->install();
    (new OutboxInstaller($dbConfigs))->install();
    $producer = Connection::fromRepository($repository);
    $producer->exec(file_get_contents(__DIR__ . '/../schema.sql'));
    $store = new MySQLStore(Connection::fromRepository($repository));
    $relay = new OutboxRelay(Connection::fromRepository($repository), $store, $config);
    $jobs = Config::registryFromRepository($repository);
    $outbox = new Outbox($jobs, $config);
    $cache = new Psr16Cache(new FilesystemAdapter('proof', 30, $cacheDirectory));
    echo 'PHP ' . PHP_VERSION . '; MySQL ' . $producer->query('SELECT VERSION()')->fetchColumn() . PHP_EOL;

    $producer->beginTransaction();
    Workflow::create($producer, $outbox, 1, 'rolled-back');
    verify($relay->run() === 0, 'Uncommitted outbox is invisible to relay');
    $producer->rollBack();
    verify($relay->run() === 0, 'Rolled-back outbox publishes nothing');
    verify(
        (int) $producer->query('SELECT COUNT(*) FROM example_records')->fetchColumn() === 0,
        'Rollback removes the domain write',
    );
    verify(
        (int) $producer->query('SELECT COUNT(*) FROM mammu_queue_jobs')->fetchColumn() === 0,
        'Rollback creates no operational job',
    );

    $producer->beginTransaction();
    $receipt = Workflow::create($producer, $outbox, 2, 'proof-replay');
    $producer->commit();
    $cache->set('record.2', 0, 30);
    verify($relay->run() === 1, 'Committed outbox publishes one job');
    $envelope = json_decode(
        (string) $producer->query('SELECT envelope FROM mammu_queue_outbox')->fetchColumn(),
        true,
        flags: JSON_THROW_ON_ERROR,
    );
    verify($store->publishOutbox($envelope)->deduplicated, 'Publication replay uses durable target receipt');
    $row = $store->job($receipt->jobId);
    verify($row !== null && $row['correlation_id'] === 'proof-replay', 'Relay preserves job ID and correlation');
    file_put_contents($cacheDirectory . '/fail-invalidation', 'once');
    $worker = new Worker($store, __DIR__ . '/bootstrap.php', $config);
    verify(
        $worker->run(maxJobs: 1, maxSeconds: 10, stopWhenEmpty: true) === 1,
        'Worker executes a real subprocess attempt',
    );
    verify(
        $store->job($receipt->jobId)['state'] === 'pending' && $cache->get('record.2') === 0,
        'Failed invalidation schedules a retry after domain commit',
    );
    verify(
        (int) $producer->query('SELECT processed_count FROM example_records WHERE id=2')->fetchColumn() === 1
        && (int) $producer->query('SELECT COUNT(*) FROM example_receipts')->fetchColumn() === 1,
        'First attempt commits both receipt and effect before invalidation fails',
    );
    usleep(1100000);
    verify(
        $worker->run(maxJobs: 1, maxSeconds: 10, stopWhenEmpty: true) === 1,
        'Retry executes in a fresh subprocess',
    );
    verify(
        $store->job($receipt->jobId)['state'] === 'completed' && !$cache->has('record.2'),
        'Retry repairs the shared filesystem cache',
    );
    verify(
        (int) $producer->query('SELECT processed_count FROM example_records WHERE id=2')->fetchColumn() === 1,
        'Retry does not repeat the committed effect',
    );
    $attempts = $producer->query('SELECT execution_id,outcome FROM mammu_queue_attempts ORDER BY attempt')->fetchAll(PDO::FETCH_ASSOC);
    verify(count($attempts) === 2 && $attempts[0]['outcome'] === 'failure' && $attempts[1]['outcome'] === 'success'
        && $attempts[0]['execution_id'] !== $attempts[1]['execution_id'], 'Attempts retain distinct execution identities');

    foreach ([3, 4, 5, 6] as $id) {
        $cache->set('record.' . $id, 0, 30);
        $producer->beginTransaction();
        Workflow::create($producer, $outbox, $id, 'proof-concurrent-' . $id);
        $producer->commit();
    }
    verify($relay->run() === 4, 'Relay publishes the concurrent consumer fixtures');
    foreach ([1, 2] as $index) {
        $process = proc_open([PHP_BINARY, __FILE__, 'worker'], [
            0 => ['file', '/dev/null', 'r'],
            1 => ['file', '/dev/null', 'a'],
            2 => ['file', $cacheDirectory . '/worker-' . $index . '.log', 'a'],
        ], $pipes);
        if (!is_resource($process)) {
            throw new RuntimeException('Cannot start concurrent worker.');
        }
        $children[] = $process;
    }
    foreach ($children as $process) {
        verify(proc_close($process) === 0, 'Concurrent worker exits successfully');
    }
    $children = [];
    verify(
        (int) $producer->query('SELECT COUNT(*) FROM mammu_queue_workers WHERE processed=2 AND stopped_at IS NOT NULL')->fetchColumn() === 2,
        'Two independent worker supervisors each process two jobs',
    );
    verify(
        (int) $producer->query("SELECT COUNT(*) FROM mammu_queue_jobs WHERE state='completed'")->fetchColumn() === 5,
        'All five committed jobs complete',
    );
    verify(
        (int) $producer->query('SELECT COUNT(*) FROM example_receipts')->fetchColumn() === 5
        && (int) $producer->query('SELECT SUM(processed_count) FROM example_records')->fetchColumn() === 5,
        'Each committed record has exactly one receipt and effect',
    );
    foreach ([3, 4, 5, 6] as $id) {
        verify(!$cache->has('record.' . $id), 'Shared cache invalidated for record ' . $id);
    }
} finally {
    foreach ($children as $process) {
        if (is_resource($process)) {
            proc_terminate($process);
            proc_close($process);
        }
    }
    $admin->exec('DROP DATABASE `' . $database . '`');
    // This directory contains only fixtures from this invocation.
    $cache = new FilesystemAdapter('proof', 30, $cacheDirectory);
    $cache->clear();
    echo 'Temporary database removed; diagnostics directory: ' . $cacheDirectory . PHP_EOL;
}
