<?php

declare(strict_types=1);

namespace Mammu\Database\Dialect;

use LogicException;

final class SqliteDialect implements DialectInterface {
    public function quoteIdentifier(string $identifier): string {
        if ($identifier === '*') {
            return '*';
        }

        return '"' . str_replace('"', '""', $identifier) . '"';
    }

    public function quoteTable(string $table, ?string $database = null): string {
        return $this->quoteIdentifier($table);
    }

    public function topClause(?int $limit, ?int $offset): string {
        return '';
    }

    public function limitOffsetClause(?int $limit, ?int $offset): string {
        $sql = '';
        if ($limit !== null) {
            $sql .= ' LIMIT ' . $limit;
        }
        if ($offset !== null) {
            if ($limit === null) {
                $sql .= ' LIMIT -1';
            }
            $sql .= ' OFFSET ' . $offset;
        }

        return $sql;
    }

    public function listTablesQuery(): string {
        return "SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%'";
    }

    public function columnsQuery(string $table): string {
        return "SELECT
            name AS \"Field\",
            type AS \"Type\",
            CASE WHEN \"notnull\" = 1 THEN 'NO' ELSE 'YES' END AS \"Null\",
            CASE WHEN pk > 0 THEN 'PRI' ELSE '' END AS \"Key\"
        FROM pragma_table_info(:table)";
    }

    public function columnsQueryParams(string $table): array {
        return ['table' => $table];
    }

    public function buildDsn(array $config): string {
        $db = $config['database'] ?? ':memory:';

        return 'sqlite:' . (is_string($db) ? $db : ':memory:');
    }

    public function autoIncrement(): string {
        return 'AUTOINCREMENT';
    }

    public function tableOptions(): string {
        return '';
    }

    public function addColumnSql(string $column, string $definition): string {
        return 'ADD COLUMN ' . $this->quoteIdentifier($column) . ' ' . $definition;
    }

    public function modifyColumnSql(string $column, string $definition): string {
        throw new LogicException('SQLite does not support ALTER COLUMN; recreate the table to alter a column.');
    }

    public function lockClause(): string {
        throw new LogicException('SQLite does not support SELECT FOR UPDATE locking.');
    }
}
