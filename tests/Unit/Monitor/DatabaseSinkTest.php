<?php

declare(strict_types=1);

use Mammu\Database\Dialect\SqliteDialect;
use Mammu\Enum\DbDriver;
use Mammu\Monitor\Config;
use Mammu\Monitor\Connection;
use Mammu\Monitor\MonitorSchema;
use Mammu\Monitor\Sinks\DatabaseSink;
use PDO;
use RuntimeException;

function sqliteMonitor(PDO $pdo): DatabaseSink {
    return new DatabaseSink(
        Config::fromArray(['enabled' => true]),
        [],
        static fn (): PDO => $pdo,
        'default',
        new SqliteDialect(),
    );
}

function createMonitorTables(PDO $pdo, array $tables): void {
    foreach ($tables as $table) {
        $pdo->exec('CREATE TABLE ' . $table . ' (id INTEGER PRIMARY KEY AUTOINCREMENT)');
    }
}

function createRequestTable(PDO $pdo): void {
    $pdo->exec(
        'CREATE TABLE mammu_monitor_requests (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            request_id TEXT NOT NULL,
            ts TEXT NOT NULL,
            method TEXT NOT NULL,
            route TEXT NOT NULL,
            version INTEGER NOT NULL,
            status INTEGER NOT NULL,
            duration_ms REAL NOT NULL,
            memory_kb INTEGER NOT NULL,
            user_id TEXT,
            env TEXT NOT NULL,
            app_release TEXT,
            dropped_events INTEGER NOT NULL,
            sample_weight REAL NOT NULL
        )',
    );
}

function createQueryTable(PDO $pdo): void {
    $pdo->exec(
        'CREATE TABLE mammu_monitor_queries (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            request_id TEXT,
            ts TEXT NOT NULL,
            sql_hash TEXT NOT NULL,
            sql_text TEXT NOT NULL,
            duration_ms REAL NOT NULL,
            connection_name TEXT NOT NULL,
            sample_weight REAL NOT NULL
        )',
    );
}

it('writes batches inside a transaction', function (): void {
    $pdo = new PDO('sqlite::memory:');
    createRequestTable($pdo);
    createQueryTable($pdo);

    $sink = sqliteMonitor($pdo);
    $sink->write([
        'requests' => [[
            'request_id' => 'req-1',
            'ts' => '2026-12-07 10:00:00',
            'method' => 'GET',
            'route' => '/health',
            'version' => 0,
            'status' => 200,
            'duration_ms' => 1.5,
            'memory_kb' => 1024,
            'user_id' => null,
            'env' => 'test',
            'app_release' => null,
            'dropped_events' => 0,
            'sample_weight' => 1.0,
        ]],
        'queries' => [[
            'request_id' => 'req-1',
            'ts' => '2026-12-07 10:00:00',
            'sql_hash' => str_repeat('a', 40),
            'sql_text' => 'SELECT ?',
            'duration_ms' => 0.5,
            'connection_name' => 'default',
            'sample_weight' => 1.0,
        ]],
    ]);

    expect((int) $pdo->query('SELECT COUNT(*) FROM mammu_monitor_requests')->fetchColumn())->toBe(1)
        ->and((int) $pdo->query('SELECT COUNT(*) FROM mammu_monitor_queries')->fetchColumn())->toBe(1);
});

it('rolls the whole batch back when one table is missing', function (): void {
    $pdo = new PDO('sqlite::memory:');
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    createRequestTable($pdo);

    $sink = sqliteMonitor($pdo);

    expect(fn (): mixed => $sink->write([
        'requests' => [[
            'request_id' => 'req-1',
            'ts' => '2026-12-07 10:00:00',
            'method' => 'GET',
            'route' => '/health',
            'version' => 0,
            'status' => 200,
            'duration_ms' => 1.5,
            'memory_kb' => 1024,
            'user_id' => null,
            'env' => 'test',
            'app_release' => null,
            'dropped_events' => 0,
            'sample_weight' => 1.0,
        ]],
        'queries' => [[
            'request_id' => 'req-1',
            'ts' => '2026-12-07 10:00:00',
            'sql_hash' => str_repeat('a', 40),
            'sql_text' => 'SELECT ?',
            'duration_ms' => 0.5,
            'connection_name' => 'default',
            'sample_weight' => 1.0,
        ]],
    ]))->toThrow(PDOException::class);

    expect((int) $pdo->query('SELECT COUNT(*) FROM mammu_monitor_requests')->fetchColumn())->toBe(0);
});

it('rejects unknown batch keys before opening a transaction', function (): void {
    $pdo = new PDO('sqlite::memory:');
    $sink = sqliteMonitor($pdo);

    expect(fn (): mixed => $sink->write(['unknown' => []]))
        ->toThrow(InvalidArgumentException::class);

    expect($pdo->inTransaction())->toBeFalse();
});

it('detects whether the monitor schema is installed', function (): void {
    $pdo = new PDO('sqlite::memory:');
    $sink = sqliteMonitor($pdo);

    expect($sink->schemaInstalled())->toBeFalse();

    createMonitorTables($pdo, MonitorSchema::TABLES);

    expect($sink->schemaInstalled())->toBeTrue();
});

it('computes the rows per statement within the parameter ceiling', function (): void {
    expect(DatabaseSink::rowsPerStatement(10))->toBe(200)
        ->and(DatabaseSink::rowsPerStatement(1))->toBe(1000)
        ->and(DatabaseSink::rowsPerStatement(5000))->toBe(1)
        ->and(DatabaseSink::rowsPerStatement(0))->toBe(1000);
});

it('builds monitor PDO parameters with the short timeout', function (): void {
    [$dsn, $options] = Connection::parameters(
        ['driver' => DbDriver::SQLite, 'database' => ':memory:'],
        2,
    );

    expect($dsn)->toBe('sqlite::memory:')
        ->and($options[PDO::ATTR_TIMEOUT])->toBe(2)
        ->and($options[PDO::ATTR_ERRMODE])->toBe(PDO::ERRMODE_EXCEPTION);
});

it('moves the timeout into the SQL Server DSN', function (): void {
    [$dsn, $options] = Connection::parameters(
        ['driver' => DbDriver::SQLServer, 'host' => 'db', 'database' => 'app', 'extras' => [PDO::ATTR_STRINGIFY_FETCHES => true]],
        3,
    );

    expect($dsn)->toContain('LoginTimeout=3')
        ->and($options[PDO::ATTR_ERRMODE])->toBe(PDO::ERRMODE_EXCEPTION)
        ->and($options)->not->toHaveKey(PDO::ATTR_TIMEOUT);
});

it('does not duplicate an existing SQL Server login timeout', function (): void {
    expect(Connection::appendLoginTimeout('sqlsrv:Server=db;LoginTimeout=9', 3))
        ->toBe('sqlsrv:Server=db;LoginTimeout=9');
});

it('opens the configured database or fails for an unknown key', function (): void {
    $config = Config::fromArray(['enabled' => true]);

    $pdo = Connection::open($config, ['default' => ['driver' => DbDriver::SQLite, 'database' => ':memory:']], 'default');

    expect($pdo)->toBeInstanceOf(PDO::class);

    expect(fn (): mixed => Connection::open($config, [], 'missing'))->toThrow(RuntimeException::class);
});
