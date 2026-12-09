<?php

declare(strict_types=1);

use Mammu\Database\Dialect\SqliteDialect;
use Mammu\Monitor\Pruner;
use PDO;
use Tests\Fixtures\Monitor\SqliteSchema;

function prunerPdo(): PDO {
    $pdo = new PDO('sqlite::memory:');
    SqliteSchema::create($pdo, [
        'mammu_monitor_requests',
        'mammu_monitor_queries',
        'mammu_monitor_exceptions',
        'mammu_monitor_external',
        'mammu_monitor_state',
        'mammu_monitor_rollups',
    ]);

    return $pdo;
}

function prunerRequest(PDO $pdo, string $ts): void {
    $stmt = $pdo->prepare(
        'INSERT INTO mammu_monitor_requests
            (request_id, ts, method, route, version, status, duration_ms, memory_kb, env, sample_weight)
         VALUES (?, ?, "GET", "/x", 0, 200, 1, 0, "testing", 1)',
    );
    $stmt->execute(['req-' . uniqid(), $ts]);
}

function prunerCount(PDO $pdo, string $table): int {
    return (int) $pdo->query('SELECT COUNT(*) FROM ' . $table)->fetchColumn();
}

it('never deletes past the rollup watermark', function (): void {
    $pdo = prunerPdo();
    // Watermark 9 days ago, older than the 7-day raw cutoff: only rows already
    // rolled up (older than the watermark) may go.
    $pdo->exec("INSERT INTO mammu_monitor_state (name, value) VALUES ('rollup_watermark', '2026-11-28 12:00:00')");

    prunerRequest($pdo, '2026-11-27 00:00:00');
    prunerRequest($pdo, '2026-12-04 00:00:00');
    prunerRequest($pdo, '2026-12-06 00:00:00');

    $deleted = (new Pruner($pdo, new SqliteDialect(), 10, 0))->pruneRaw(
        new DateTimeImmutable('2026-12-07 12:00:00', new DateTimeZone('UTC')),
        7,
    );

    expect($deleted)->toBe(1)
        ->and(prunerCount($pdo, 'mammu_monitor_requests'))->toBe(2);
});

it('always deletes below the hard ceiling when the rollup is stopped', function (): void {
    $pdo = prunerPdo();
    $pdo->exec("INSERT INTO mammu_monitor_state (name, value) VALUES ('rollup_watermark', '2026-01-01 00:00:00')");

    prunerRequest($pdo, '2026-12-02 00:00:00');
    prunerRequest($pdo, '2026-12-04 00:00:00');

    $deleted = (new Pruner($pdo, new SqliteDialect(), 10, 0))->pruneRaw(
        new DateTimeImmutable('2026-12-07 12:00:00', new DateTimeZone('UTC')),
        1,
    );

    expect($deleted)->toBe(1)
        ->and(prunerCount($pdo, 'mammu_monitor_requests'))->toBe(1);
});

it('uses now minus rawDays when there is no watermark', function (): void {
    $pdo = prunerPdo();

    prunerRequest($pdo, '2026-11-28 00:00:00');
    prunerRequest($pdo, '2026-12-02 00:00:00');

    $deleted = (new Pruner($pdo, new SqliteDialect(), 1, 0))->pruneRaw(
        new DateTimeImmutable('2026-12-07 12:00:00', new DateTimeZone('UTC')),
        7,
    );

    expect($deleted)->toBe(1)
        ->and(prunerCount($pdo, 'mammu_monitor_requests'))->toBe(1);
});

it('deletes old aggregates', function (): void {
    $pdo = prunerPdo();
    $stmt = $pdo->prepare(
        'INSERT INTO mammu_monitor_rollups
            (bucket_hour, metric, metric_key, hits, errors, sum_ms, max_ms, histogram, sample_text, last_ts)
         VALUES (?, "request", "/x", 1, 0, 1, 1, "[]", NULL, NULL)',
    );
    $stmt->execute(['2026-01-01 00:00:00']);
    $stmt->execute(['2026-12-06 00:00:00']);

    $deleted = (new Pruner($pdo, new SqliteDialect(), 10, 0))->pruneAggregates(
        new DateTimeImmutable('2026-12-07 12:00:00', new DateTimeZone('UTC')),
        30,
    );

    expect($deleted)->toBe(1)
        ->and(prunerCount($pdo, 'mammu_monitor_rollups'))->toBe(1);
});

it('deletes every batch until the table is clean', function (): void {
    $pdo = prunerPdo();

    foreach (['2026-11-01', '2026-11-02', '2026-11-03'] as $day) {
        prunerRequest($pdo, $day . ' 00:00:00');
    }

    $deleted = (new Pruner($pdo, new SqliteDialect(), 1, 0))->pruneRaw(
        new DateTimeImmutable('2026-12-07 12:00:00', new DateTimeZone('UTC')),
        7,
    );

    expect($deleted)->toBe(3)
        ->and(prunerCount($pdo, 'mammu_monitor_requests'))->toBe(0);
});

it('rejects invalid retention values', function (): void {
    $pruner = new Pruner(prunerPdo(), new SqliteDialect());
    $now = new DateTimeImmutable('now');

    expect(fn (): int => $pruner->pruneRaw($now, 0))->toThrow(InvalidArgumentException::class)
        ->and(fn (): int => $pruner->pruneRaw($now, Pruner::MAX_RAW_DAYS + 1))
        ->toThrow(InvalidArgumentException::class)
        ->and(fn (): int => $pruner->pruneAggregates($now, 0))->toThrow(InvalidArgumentException::class);
});

it('rejects a partially installed execution schema', function (): void {
    $pdo = new PDO('sqlite::memory:');
    SqliteSchema::create($pdo, ['mammu_monitor_requests', 'mammu_monitor_executions']);

    expect(fn (): array => Pruner::rawTables($pdo, new SqliteDialect()))
        ->toThrow(RuntimeException::class);
});
