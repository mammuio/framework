<?php

declare(strict_types=1);

use Mammu\Database\Dialect\SqliteDialect;
use Mammu\Monitor\Config;
use Mammu\Monitor\Histogram;
use Mammu\Monitor\Reader;
use PDO;
use Tests\Fixtures\Monitor\SqliteSchema;

function readerPdo(): PDO {
    $pdo = new PDO('sqlite::memory:');
    SqliteSchema::create($pdo);

    return $pdo;
}

function reader(): Reader {
    return new Reader(
        Config::fromArray(['enabled' => true]),
        [],
        null,
        'default',
        new SqliteDialect(),
    );
}

function readerWith(PDO $pdo): Reader {
    return new Reader(
        Config::fromArray(['enabled' => true]),
        [],
        $pdo,
        'default',
        new SqliteDialect(),
    );
}

/**
 * @param list<float> $histogram
 */
function readerRollup(
    PDO $pdo,
    string $hour,
    string $metric,
    string $key,
    float $hits,
    float $errors,
    float $sumMs,
    float $maxMs,
    ?string $sampleText = null,
    ?string $lastTs = null,
    ?array $histogram = null,
): void {
    $stmt = $pdo->prepare(
        'INSERT INTO mammu_monitor_rollups
            (bucket_hour, metric, metric_key, hits, errors, sum_ms, max_ms, histogram, sample_text, last_ts)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
    );
    $stmt->execute([
        $hour,
        $metric,
        $key,
        $hits,
        $errors,
        $sumMs,
        $maxMs,
        Histogram::encode($histogram ?? Histogram::empty()),
        $sampleText,
        $lastTs,
    ]);
}

it('ranks routes with error rate, average and percentiles', function (): void {
    $pdo = readerPdo();
    readerRollup($pdo, '2026-12-07 10:00:00', 'request', 'GET /users', 2, 1, 300, 200, null, '2026-12-07 10:30:00', [0, 0, 0, 0, 2]);
    readerRollup($pdo, '2026-12-07 10:00:00', 'request', 'GET /health', 5, 0, 100, 30, null, '2026-12-07 10:20:00', [5]);

    $rows = readerWith($pdo)->routes(
        new DateTimeImmutable('2026-12-07 09:00:00', new DateTimeZone('UTC')),
        new DateTimeImmutable('2026-12-07 12:00:00', new DateTimeZone('UTC')),
    );

    expect($rows)->toHaveCount(2)
        ->and($rows[0]['method'])->toBe('GET')
        ->and($rows[0]['route'])->toBe('/users')
        ->and($rows[0]['hits'])->toBe(2.0)
        ->and($rows[0]['errors'])->toBe(1.0)
        ->and($rows[0]['errorRate'])->toBe(0.5)
        ->and($rows[0]['avgMs'])->toBe(150.0)
        ->and($rows[0]['maxMs'])->toBe(200.0)
        ->and($rows[0]['p95Ms'])->toBeFloat();
});

it('splits external keys at the first colon', function (): void {
    $pdo = readerPdo();
    readerRollup($pdo, '2026-12-07 10:00:00', 'external', 'http:api.example', 3, 1, 60, 30);
    readerRollup($pdo, '2026-12-07 10:00:00', 'external', 'mail:smtp.example', 1, 0, 10, 10);

    $rows = readerWith($pdo)->external(
        new DateTimeImmutable('2026-12-07 09:00:00', new DateTimeZone('UTC')),
        new DateTimeImmutable('2026-12-07 12:00:00', new DateTimeZone('UTC')),
    );

    expect($rows[0]['kind'])->toBe('http')
        ->and($rows[0]['target'])->toBe('api.example')
        ->and($rows[1]['kind'])->toBe('mail')
        ->and($rows[1]['target'])->toBe('smtp.example');
});

it('reads the latest sample text of queries and exceptions', function (): void {
    $pdo = readerPdo();
    readerRollup($pdo, '2026-12-07 10:00:00', 'query', 'hash-a', 1, 0, 20, 20, 'SELECT old');
    readerRollup($pdo, '2026-12-07 11:00:00', 'query', 'hash-a', 2, 0, 80, 50, 'SELECT new');
    readerRollup($pdo, '2026-12-07 10:00:00', 'exception', 'RuntimeException', 1, 1, 0, 0, 'old boom', '2026-12-07 10:30:00');
    readerRollup($pdo, '2026-12-07 11:00:00', 'exception', 'RuntimeException', 2, 2, 0, 0, 'new boom', '2026-12-07 11:30:00');

    $from = new DateTimeImmutable('2026-12-07 09:00:00', new DateTimeZone('UTC'));
    $to = new DateTimeImmutable('2026-12-07 12:00:00', new DateTimeZone('UTC'));

    $queries = readerWith($pdo)->slowQueries($from, $to);
    $exceptions = readerWith($pdo)->exceptions($from, $to);

    expect($queries[0]['sqlHash'])->toBe('hash-a')
        ->and($queries[0]['sql'])->toBe('SELECT new')
        ->and($queries[0]['hits'])->toBe(3.0)
        ->and($exceptions[0]['exceptionClass'])->toBe('RuntimeException')
        ->and($exceptions[0]['hits'])->toBe(3.0)
        ->and($exceptions[0]['message'])->toBe('new boom')
        ->and($exceptions[0]['lastTs'])->toBe('2026-12-07 11:30:00');
});

it('builds the throughput series in ascending hour order', function (): void {
    $pdo = readerPdo();
    readerRollup($pdo, '2026-12-07 11:00:00', 'request', 'GET /x', 2, 1, 100, 80);
    readerRollup($pdo, '2026-12-07 10:00:00', 'request', 'GET /x', 1, 0, 40, 40);

    $rows = readerWith($pdo)->throughput(
        new DateTimeImmutable('2026-12-07 09:00:00', new DateTimeZone('UTC')),
        new DateTimeImmutable('2026-12-07 12:00:00', new DateTimeZone('UTC')),
    );

    expect($rows)->toHaveCount(2)
        ->and($rows[0]['hour'])->toBe('2026-12-07 10:00:00')
        ->and($rows[0]['avgMs'])->toBe(40.0)
        ->and($rows[1]['hits'])->toBe(2.0);
});

it('returns empty results for an inverted range', function (): void {
    $reader = reader();

    $from = new DateTimeImmutable('2026-12-07 12:00:00', new DateTimeZone('UTC'));
    $to = new DateTimeImmutable('2026-12-07 09:00:00', new DateTimeZone('UTC'));

    expect($reader->routes($from, $to))->toBe([])
        ->and($reader->throughput($from, $to))->toBe([]);
});

it('accepts the legacy snake_case ordering alias', function (): void {
    $pdo = readerPdo();
    readerRollup($pdo, '2026-12-07 10:00:00', 'request', 'GET /slow', 1, 0, 1000, 1000);
    readerRollup($pdo, '2026-12-07 10:00:00', 'request', 'GET /fast', 1, 0, 1, 1);

    $rows = readerWith($pdo)->routes(
        new DateTimeImmutable('2026-12-07 09:00:00', new DateTimeZone('UTC')),
        new DateTimeImmutable('2026-12-07 12:00:00', new DateTimeZone('UTC')),
        20,
        'sum_ms',
    );

    expect($rows[0]['route'])->toBe('/slow');
});

it('reads the raw detail of a request with camelCase columns', function (): void {
    $pdo = readerPdo();
    $pdo->exec(
        'INSERT INTO mammu_monitor_requests
            (request_id, ts, method, route, version, status, duration_ms, memory_kb, env, sample_weight)
         VALUES ("req-12345678", "2026-12-07 10:00:00", "GET", "/x", 0, 200, 1, 0, "testing", 1)',
    );
    $pdo->exec(
        'INSERT INTO mammu_monitor_queries
            (request_id, ts, sql_hash, sql_text, duration_ms, connection_name, sample_weight)
         VALUES ("req-12345678", "2026-12-07 10:00:00", "h", "SELECT 1", 1, "default", 1)',
    );

    $detail = readerWith($pdo)->request('req-12345678');

    expect($detail)->not->toBeNull()
        ->and($detail['request']['requestId'])->toBe('req-12345678')
        ->and($detail['request']['sampleWeight'])->toBe(1.0)
        ->and($detail['queries'])->toHaveCount(1)
        ->and($detail['queries'][0]['sqlHash'])->toBe('h')
        ->and($detail['exceptions'])->toBe([]);
});

it('reads an execution detail and validates its id', function (): void {
    $pdo = readerPdo();
    $id = str_repeat('a', 32);
    $stmt = $pdo->prepare(
        'INSERT INTO mammu_monitor_executions
            (execution_id, correlation_id, kind, name, ts, outcome, duration_ms, memory_kb, env, sample_weight)
         VALUES (?, "corr-1", "command", "backup", "2026-12-07 10:00:00", "success", 10, 0, "testing", 1)',
    );
    $stmt->execute([$id]);

    $reader = readerWith($pdo);

    expect($reader->execution('not-an-id'))->toBeNull()
        ->and($reader->execution($id)['execution']['executionId'])->toBe($id)
        ->and($reader->execution(str_repeat('b', 32)))->toBeNull();
});
