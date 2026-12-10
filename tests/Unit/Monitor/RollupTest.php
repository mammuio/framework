<?php

declare(strict_types=1);

use Mammu\Database\Dialect\SqliteDialect;
use Mammu\Monitor\Config;
use Mammu\Monitor\Histogram;
use Mammu\Monitor\Reader;
use Mammu\Monitor\Rollup;
use PDO;
use Tests\Fixtures\Monitor\SqliteSchema;

function rollupPdo(): PDO {
    $pdo = new PDO('sqlite::memory:');
    SqliteSchema::create($pdo);

    return $pdo;
}

function rollupRequest(
    PDO $pdo,
    string $ts,
    string $method,
    string $route,
    int $status,
    float $durationMs,
    float $weight = 1.0,
): void {
    $stmt = $pdo->prepare(
        'INSERT INTO mammu_monitor_requests
            (request_id, ts, method, route, version, status, duration_ms, memory_kb, env, sample_weight)
         VALUES (?, ?, ?, ?, 0, ?, ?, 0, "testing", ?)',
    );
    $stmt->execute(['req-' . uniqid(), $ts, $method, $route, $status, $durationMs, $weight]);
}

function rollupQuery(PDO $pdo, string $ts, string $hash, string $text, float $durationMs): void {
    $stmt = $pdo->prepare(
        'INSERT INTO mammu_monitor_queries
            (request_id, ts, sql_hash, sql_text, duration_ms, connection_name, sample_weight)
         VALUES (?, ?, ?, ?, ?, "default", 1)',
    );
    $stmt->execute(['req-1', $ts, $hash, $text, $durationMs]);
}

function rollupException(PDO $pdo, string $ts, string $class, string $message): void {
    $stmt = $pdo->prepare(
        'INSERT INTO mammu_monitor_exceptions
            (request_id, ts, exception_class, message, file, line_no, trace_hash, trace, sample_weight)
         VALUES (?, ?, ?, ?, "/app/x.php", 7, ?, "trace", 1)',
    );
    $stmt->execute(['req-1', $ts, $class, $message, sha1($class)]);
}

function rollupExternal(PDO $pdo, string $ts, string $kind, string $target, ?int $status): void {
    $stmt = $pdo->prepare(
        'INSERT INTO mammu_monitor_external
            (request_id, ts, kind, target, duration_ms, status, sample_weight)
         VALUES (?, ?, ?, ?, 10, ?, 1)',
    );
    $stmt->execute(['req-1', $ts, $kind, $target, $status]);
}

function rollupExecution(PDO $pdo, string $ts, string $kind, string $name, string $outcome): void {
    $stmt = $pdo->prepare(
        'INSERT INTO mammu_monitor_executions
            (execution_id, correlation_id, kind, name, ts, outcome, duration_ms, memory_kb, env, sample_weight)
         VALUES (?, ?, ?, ?, ?, ?, 100, 0, "testing", 1)',
    );
    $stmt->execute([bin2hex(random_bytes(16)), 'corr-1', $kind, $name, $ts, $outcome]);
}

/**
 * @return list<array<string, mixed>>
 */
function rollupRows(PDO $pdo, string $metric, string $key): array {
    $stmt = $pdo->prepare(
        'SELECT * FROM mammu_monitor_rollups WHERE bucket_hour = ? AND metric = ? AND metric_key = ?',
    );
    $stmt->execute(['2026-12-07 10:00:00', $metric, $key]);

    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

it('aggregates every raw metric of a complete hour', function (): void {
    $pdo = rollupPdo();
    $hour = '2026-12-07 10:';
    $now = new DateTimeImmutable('2026-12-07 11:10:00', new DateTimeZone('UTC'));

    rollupRequest($pdo, $hour . '05:00', 'GET', '/users', 200, 100.0, 1.0);
    rollupRequest($pdo, $hour . '10:00', 'GET', '/users', 500, 300.0, 2.0);
    rollupRequest($pdo, $hour . '15:00', 'POST', '/users', 201, 50.0, 1.0);
    rollupQuery($pdo, $hour . '06:00', 'hash-a', 'SELECT 1', 40.0);
    rollupQuery($pdo, $hour . '07:00', 'hash-a', 'SELECT 1', 60.0);
    rollupException($pdo, $hour . '08:00', 'RuntimeException', 'boom');
    rollupExternal($pdo, $hour . '09:00', 'http', 'api.example', 200);
    rollupExternal($pdo, $hour . '09:30', 'http', 'api.example', null);
    rollupExecution($pdo, $hour . '11:00', 'command', 'backup', 'success');
    rollupExecution($pdo, $hour . '12:00', 'job', 'report', 'failure');

    $result = (new Rollup($pdo, new SqliteDialect()))->run($now);

    expect($result)->toBe([
        'hours' => 1,
        'rows' => 7,
        'watermark' => '2026-12-07 11:00:00',
        'reaggregated' => 0,
        'skipped' => 0,
    ]);

    $requests = rollupRows($pdo, 'request', 'GET /users');
    expect($requests)->toHaveCount(1)
        ->and((float) $requests[0]['hits'])->toBe(3.0)
        ->and((float) $requests[0]['errors'])->toBe(2.0)
        ->and((float) $requests[0]['sum_ms'])->toBe(700.0)
        ->and((float) $requests[0]['max_ms'])->toBe(300.0)
        ->and(array_sum(Histogram::decode((string) $requests[0]['histogram'])))->toBe(3.0);

    $query = rollupRows($pdo, 'query', 'hash-a');
    expect((float) $query[0]['hits'])->toBe(2.0)
        ->and($query[0]['sample_text'])->toBe('SELECT 1');

    $exception = rollupRows($pdo, 'exception', 'RuntimeException');
    expect((float) $exception[0]['errors'])->toBe(1.0)
        ->and($exception[0]['sample_text'])->toBe('boom');

    $external = rollupRows($pdo, 'external', 'http:api.example');
    expect((float) $external[0]['hits'])->toBe(2.0)
        ->and((float) $external[0]['errors'])->toBe(1.0);

    $command = rollupRows($pdo, 'command', 'backup');
    expect((float) $command[0]['hits'])->toBe(1.0)
        ->and((float) $command[0]['errors'])->toBe(0.0);

    $job = rollupRows($pdo, 'job', 'report');
    expect((float) $job[0]['errors'])->toBe(1.0);
});

it('is idempotent and re-aggregates recent hours on the next run', function (): void {
    $pdo = rollupPdo();
    $now = new DateTimeImmutable('2026-12-07 11:10:00', new DateTimeZone('UTC'));

    rollupRequest($pdo, '2026-12-07 10:05:00', 'GET', '/users', 200, 100.0);

    $rollup = new Rollup($pdo, new SqliteDialect());
    $rollup->run($now);

    // A late raw row arrives after the watermark advanced.
    rollupRequest($pdo, '2026-12-07 10:55:00', 'GET', '/users', 200, 100.0);

    $result = $rollup->run($now);

    expect($result['hours'])->toBe(0)
        ->and($result['reaggregated'])->toBe(1)
        ->and($result['watermark'])->toBe('2026-12-07 11:00:00');

    $requests = rollupRows($pdo, 'request', 'GET /users');
    expect($requests)->toHaveCount(1)
        ->and((float) $requests[0]['hits'])->toBe(2.0);
});

it('waits for the grace period before aggregating the hour', function (): void {
    $pdo = rollupPdo();
    rollupRequest($pdo, '2026-12-07 10:05:00', 'GET', '/users', 200, 100.0);

    // 11:03 is still inside the 300 s grace of the 11:00 boundary.
    $result = (new Rollup($pdo, new SqliteDialect()))
        ->run(new DateTimeImmutable('2026-12-07 11:03:00', new DateTimeZone('UTC')));

    expect($result['hours'])->toBe(0)
        ->and($result['watermark'])->toBeNull();
});

it('returns empty counters when the raw tables are empty', function (): void {
    $result = (new Rollup(rollupPdo(), new SqliteDialect()))
        ->run(new DateTimeImmutable('2026-12-07 11:10:00', new DateTimeZone('UTC')));

    expect($result)->toBe([
        'hours' => 0,
        'rows' => 0,
        'watermark' => null,
        'reaggregated' => 0,
        'skipped' => 0,
    ]);
});

it('merges keys that collide after case normalization', function (): void {
    $pdo = rollupPdo();
    rollupRequest($pdo, '2026-12-07 10:05:00', 'GET', '/users', 200, 100.0);
    rollupRequest($pdo, '2026-12-07 10:06:00', 'get', '/users', 200, 100.0);

    (new Rollup($pdo, new SqliteDialect()))
        ->run(new DateTimeImmutable('2026-12-07 11:10:00', new DateTimeZone('UTC')));

    $rows = $pdo->query("SELECT metric_key, hits FROM mammu_monitor_rollups WHERE metric = 'request'")
        ->fetchAll(PDO::FETCH_ASSOC);

    expect($rows)->toHaveCount(1)
        ->and((float) $rows[0]['hits'])->toBe(2.0);
});

it('rejects an invalid maxHours', function (): void {
    $rollup = new Rollup(rollupPdo(), new SqliteDialect());

    expect(fn (): array => $rollup->run(new DateTimeImmutable('now'), 0))
        ->toThrow(InvalidArgumentException::class);
});

it('counts weighted 4xx separately from 5xx and the reader exposes it', function (): void {
    $pdo = rollupPdo();
    $now = new DateTimeImmutable('2026-12-07 14:00:00', new DateTimeZone('UTC'));
    $hour = '2026-12-07 10:';
    rollupRequest($pdo, $hour . '01:00', 'GET', '/orders', 200, 10.0, 1.0);
    rollupRequest($pdo, $hour . '02:00', 'GET', '/orders', 404, 10.0, 1.0);
    rollupRequest($pdo, $hour . '03:00', 'GET', '/orders', 401, 10.0, 2.0);
    rollupRequest($pdo, $hour . '04:00', 'GET', '/orders', 500, 10.0, 1.0);

    (new Rollup($pdo, new SqliteDialect()))->run($now);

    $row = rollupRows($pdo, 'request', 'GET /orders')[0];
    expect((float) $row['errors'])->toBe(1.0)
        ->and((float) $row['client_errors'])->toBe(3.0);

    $reader = new Reader(Config::fromArray(['enabled' => true]), [], $pdo, 'default', new SqliteDialect());
    $routes = $reader->routes(new DateTimeImmutable('2026-12-07 09:00:00', new DateTimeZone('UTC')), $now);
    $series = $reader->throughput(new DateTimeImmutable('2026-12-07 09:00:00', new DateTimeZone('UTC')), $now);

    expect($routes[0]['clientErrors'])->toBe(3.0)
        ->and($routes[0]['clientErrorRate'])->toBe(0.6)
        ->and($series[0]['clientErrors'])->toBe(3.0);
});

it('keeps rolling up and reading on a schema that predates client_errors', function (): void {
    $pdo = new PDO('sqlite::memory:');
    SqliteSchema::create($pdo);
    $pdo->exec('ALTER TABLE mammu_monitor_rollups DROP COLUMN client_errors');
    $now = new DateTimeImmutable('2026-12-07 14:00:00', new DateTimeZone('UTC'));
    rollupRequest($pdo, '2026-12-07 10:01:00', 'GET', '/orders', 404, 10.0, 1.0);

    (new Rollup($pdo, new SqliteDialect()))->run($now);

    $reader = new Reader(Config::fromArray(['enabled' => true]), [], $pdo, 'default', new SqliteDialect());
    $routes = $reader->routes(new DateTimeImmutable('2026-12-07 09:00:00', new DateTimeZone('UTC')), $now);

    expect($routes[0]['hits'])->toBe(1.0)
        ->and($routes[0]['clientErrors'])->toBe(0.0);
});
