<?php

declare(strict_types=1);

use Mammu\Database\Dialect\DialectInterface;
use Mammu\Database\Dialect\MySqlDialect;
use Mammu\Database\Dialect\PostgreSqlDialect;
use Mammu\Database\Dialect\SqliteDialect;
use Mammu\Database\Dialect\SqlServerDialect;
use Mammu\Monitor\SqlDate;

it('uses the ISO form with T only on SQL Server', function (): void {
    expect(SqlDate::bind('2026-10-24 10:00:00', new SqlServerDialect()))->toBe('2026-10-24T10:00:00');
});

it('keeps the space form on the other dialects', function (DialectInterface $dialect): void {
    expect(SqlDate::bind('2026-10-24 10:00:00', $dialect))->toBe('2026-10-24 10:00:00');
})->with([
    'mysql' => fn (): MySqlDialect => new MySqlDialect(),
    'postgresql' => fn (): PostgreSqlDialect => new PostgreSqlDialect(),
    'sqlite' => fn (): SqliteDialect => new SqliteDialect(),
]);

it('returns malformed input unchanged', function (string $value): void {
    expect(SqlDate::bind($value, new SqlServerDialect()))->toBe($value);
})->with(['', '2026-10-24', '2026-10-24T10:00:00', '2026-10-24 10:00:00.000', "2026-10-24 10:00:00\n", 'garbage']);
