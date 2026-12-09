<?php

declare(strict_types=1);

namespace Mammu\Database\Dialect;

final class MySqlDialect implements DialectInterface {
    public function quoteIdentifier(string $identifier): string {
        if ($identifier === '*') {
            return '*';
        }

        return '`' . str_replace('`', '``', $identifier) . '`';
    }

    public function quoteTable(string $table, ?string $database = null): string {
        if ($database !== null) {
            return $this->quoteIdentifier($database) . '.' . $this->quoteIdentifier($table);
        }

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
            $sql .= ' OFFSET ' . $offset;
        }

        return $sql;
    }

    public function listTablesQuery(): string {
        return 'SHOW TABLES';
    }

    public function columnsQuery(string $table): string {
        return 'SHOW COLUMNS FROM `' . str_replace('`', '``', $table) . '`';
    }

    public function columnsQueryParams(string $table): array {
        return [];
    }

    public function buildDsn(array $config): string {
        $hostValue = $config['hostname'] ?? $config['host'] ?? '127.0.0.1';
        $host = is_string($hostValue) ? $hostValue : '127.0.0.1';
        $dbValue = $config['database'] ?? '';
        $db = is_string($dbValue) ? $dbValue : '';
        $portValue = $config['port'] ?? 3306;
        $port = is_numeric($portValue) ? (int) $portValue : 3306;

        return "mysql:host={$host};dbname={$db};port={$port};charset=utf8mb4";
    }

    public function autoIncrement(): string {
        return 'AUTO_INCREMENT';
    }

    public function tableOptions(): string {
        return ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
    }

    public function addColumnSql(string $column, string $definition): string {
        return 'ADD COLUMN ' . $this->quoteIdentifier($column) . ' ' . $definition;
    }

    public function modifyColumnSql(string $column, string $definition): string {
        return 'MODIFY COLUMN ' . $this->quoteIdentifier($column) . ' ' . $definition;
    }

    public function lockClause(): string {
        return ' FOR UPDATE';
    }
}
