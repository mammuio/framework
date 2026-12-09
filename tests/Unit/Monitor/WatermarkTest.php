<?php

declare(strict_types=1);

use Mammu\Database\Dialect\SqliteDialect;
use Mammu\Monitor\Watermark;
use PDO;
use Tests\Fixtures\Monitor\SqliteSchema;

function watermark(PDO $pdo): Watermark {
    return new Watermark($pdo, new SqliteDialect());
}

it('returns null when the state table does not exist', function (): void {
    $pdo = new PDO('sqlite::memory:');

    expect(watermark($pdo)->read())->toBeNull();
});

it('writes and reads the watermark by round-trip', function (): void {
    $pdo = new PDO('sqlite::memory:');
    SqliteSchema::create($pdo, ['mammu_monitor_state']);

    $watermark = watermark($pdo);

    expect($watermark->read())->toBeNull();

    $watermark->write('2026-12-07 10:00:00');
    expect($watermark->read())->toBe('2026-12-07 10:00:00');

    $watermark->write('2026-12-07 11:00:00');
    expect($watermark->read())->toBe('2026-12-07 11:00:00');

    $count = $pdo->query('SELECT COUNT(*) FROM mammu_monitor_state')->fetchColumn();
    expect((int) $count)->toBe(1);
});

it('returns null for an invalid stored value', function (): void {
    $pdo = new PDO('sqlite::memory:');
    SqliteSchema::create($pdo, ['mammu_monitor_state']);
    $pdo->exec("INSERT INTO mammu_monitor_state (name, value) VALUES ('rollup_watermark', 'not-a-date')");

    expect(watermark($pdo)->read())->toBeNull();
});

it('joins the caller transaction instead of committing it', function (): void {
    $pdo = new PDO('sqlite::memory:');
    SqliteSchema::create($pdo, ['mammu_monitor_state']);

    $pdo->beginTransaction();
    watermark($pdo)->write('2026-12-07 10:00:00');

    expect($pdo->inTransaction())->toBeTrue();

    $pdo->rollBack();

    expect(watermark($pdo)->read())->toBeNull();
});
