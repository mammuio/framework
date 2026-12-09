<?php

declare(strict_types=1);

namespace Mammu\Examples\Monitor;

use DateTimeImmutable;
use DateTimeZone;
use Mammu\Database\Dialect\MySqlDialect;
use Mammu\Enum\DbDriver;
use Mammu\Monitor\Config;
use Mammu\Monitor\Installer;
use Mammu\Monitor\Monitor;
use Mammu\Monitor\Pruner;
use Mammu\Monitor\Reader;
use Mammu\Monitor\Rollup;
use PDO;
use RuntimeException;

require __DIR__ . '/../../vendor/autoload.php';

function verify(bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
    echo 'PASS: ' . $message . PHP_EOL;
}

$database = 'mammu_monitor_proof_' . bin2hex(random_bytes(8));
$admin = new PDO('mysql:host=127.0.0.1;port=33384;charset=utf8mb4', 'root', '', [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
]);
$admin->exec('CREATE DATABASE `' . $database . '`');
try {
    $dbConfigs = ['default' => [
        'driver' => DbDriver::MySQL, 'host' => '127.0.0.1', 'port' => 33384,
        'database' => $database, 'user' => 'root', 'password' => '',
    ]];
    $config = Config::fromArray(['enabled' => true, 'sample' => ['normal' => 1]]);
    $installer = new Installer($config, $dbConfigs);
    $installer->install();
    $installer->install();
    verify($installer->isInstalled(), 'Ten migrations install idempotently');
    $pdo = new PDO('mysql:host=127.0.0.1;port=33384;dbname=' . $database, 'root', '', [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    ]);
    echo 'PHP ' . PHP_VERSION . '; MySQL ' . $pdo->query('SELECT VERSION()')->fetchColumn() . PHP_EOL;
    verify((int) $pdo->query('SELECT COUNT(*) FROM mammu_monitor_migrations')->fetchColumn() === 10, 'Separate migration history');
    $monitor = new Monitor($config, $dbConfigs, environment: 'testing');
    $monitor->boot('GET');
    $monitor->route('/proof', 'GET', 1);
    $firstId = $monitor->requestId();
    $start = $monitor->queryStart();
    $monitor->queryEnd($start, 'SELECT 123', 'default');
    $monitor->external('http', 'example.invalid', 10, 200);
    $monitor->exception(new RuntimeException('Expected proof failure'));
    $monitor->flush(500);
    $monitor->boot('GET');
    $monitor->route('/clean', 'GET', 1);
    $secondId = $monitor->requestId();
    $monitor->flush(200);
    verify($firstId !== $secondId, 'Consecutive requests have distinct identities');
    verify((int) $pdo->query('SELECT COUNT(*) FROM mammu_monitor_requests')->fetchColumn() === 2, 'Both requests persisted');
    $statement = $pdo->prepare('SELECT COUNT(*) FROM mammu_monitor_exceptions WHERE request_id = ?');
    $statement->execute([$secondId]);
    verify((int) $statement->fetchColumn() === 0, 'Exception state does not leak');
    $reader = new Reader($config, $dbConfigs);
    verify($reader->request((string) $firstId) !== null, 'Reader retrieves raw request');
    foreach (['requests', 'queries', 'external', 'exceptions'] as $table) {
        $pdo->exec('UPDATE mammu_monitor_' . $table . " SET ts = '2026-11-01 10:05:00'");
    }
    $dialect = new MySqlDialect();
    $now = new DateTimeImmutable('2026-11-01 11:10:00', new DateTimeZone('UTC'));
    $rollup = new Rollup($pdo, $dialect);
    $result = $rollup->run($now);
    verify($result['hours'] === 1 && $result['rows'] >= 4, 'Requests, SQL, exceptions and external calls aggregate');
    $rollup->run($now);
    $routes = $reader->routes(new DateTimeImmutable('2026-11-01 10:00:00 UTC'), $now);
    verify(count($routes) === 2 && array_sum(array_column($routes, 'hits')) === 2.0, 'Reaggregation is idempotent');
    $pruner = new Pruner($pdo, $dialect, 10, 0);
    $later = new DateTimeImmutable('2026-12-08 12:00:00 UTC');
    verify($pruner->pruneRaw($later, 7) >= 5, 'Retention removes expired raw telemetry');
    verify($pruner->pruneAggregates($later, 30) >= 4, 'Retention removes expired aggregates');
    verify(!$pdo->inTransaction(), 'Maintenance leaves no open transaction');
} finally {
    $admin->exec('DROP DATABASE `' . $database . '`');
    echo 'Removed isolated Monitor database.' . PHP_EOL;
}
