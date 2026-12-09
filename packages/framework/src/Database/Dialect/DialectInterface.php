<?php

declare(strict_types=1);

namespace Mammu\Database\Dialect;

interface DialectInterface {
    public function quoteIdentifier(string $identifier): string;

    public function quoteTable(string $table, ?string $database = null): string;

    public function topClause(?int $limit, ?int $offset): string;

    public function limitOffsetClause(?int $limit, ?int $offset): string;

    public function listTablesQuery(): string;

    public function columnsQuery(string $table): string;

    /**
     * @return array<string, string>
     */
    public function columnsQueryParams(string $table): array;

    /**
     * @param array<string, mixed> $config
     */
    public function buildDsn(array $config): string;

    public function autoIncrement(): string;

    public function tableOptions(): string;

    public function addColumnSql(string $column, string $definition): string;

    public function modifyColumnSql(string $column, string $definition): string;

    /**
     * Returns the locking clause appended at the end of a SELECT statement.
     *
     * MySQL / PostgreSQL → " FOR UPDATE"
     * SQLite / SQL Server → throws LogicException (no validated SELECT-level row lock)
     */
    public function lockClause(): string;
}
