<?php

declare(strict_types=1);

use Mammu\Database\Dialect\DialectFactory;
use Mammu\Database\Dialect\MySqlDialect;
use Mammu\Database\Dialect\PostgreSqlDialect;
use Mammu\Database\Dialect\SqliteDialect;
use Mammu\Database\Dialect\SqlServerDialect;
use Mammu\Enum\DbDriver;

it('builds all four database dialects from enum or legacy integer config', function (): void {
    expect(DialectFactory::make(DbDriver::MySQL))->toBeInstanceOf(MySqlDialect::class)
        ->and(DialectFactory::make(2))->toBeInstanceOf(SqlServerDialect::class)
        ->and(DialectFactory::make(DbDriver::PostgreSQL))->toBeInstanceOf(PostgreSqlDialect::class)
        ->and(DialectFactory::fromConfig(['driver' => 4]))->toBeInstanceOf(SqliteDialect::class);
});

it('quotes identifiers, tables, and pagination clauses per dialect', function (): void {
    $mysql = new MySqlDialect();
    $pgsql = new PostgreSqlDialect();
    $mssql = new SqlServerDialect();
    $sqlite = new SqliteDialect();

    expect($mysql->quoteTable('users', 'app'))->toBe('`app`.`users`')
        ->and($pgsql->quoteTable('users', 'app'))->toBe('"users"')
        ->and($mssql->quoteTable('users', 'app'))->toBe('[app].[dbo].[users]')
        ->and($mssql->topClause(10, null))->toBe('TOP 10 ')
        ->and($mssql->limitOffsetClause(10, 20))->toBe(' OFFSET 20 ROWS FETCH NEXT 10 ROWS ONLY')
        ->and($sqlite->limitOffsetClause(null, 5))->toBe(' LIMIT -1 OFFSET 5');
});
