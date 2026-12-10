<?php

declare(strict_types=1);

namespace Mammu\Database;

use InvalidArgumentException;
use PDO;

final class Update {
    public function __construct(
        private readonly ConnectionManager $connections,
    ) {
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed> $params
     */
    public function update(
        string $table,
        array $data,
        string $terms,
        array $params = [],
        string $database = 'default',
    ): int {
        if ($data === []) {
            throw new InvalidArgumentException('Update payload cannot be empty');
        }

        $pdo = $this->connections->getConnection($database);
        $dialect = $this->connections->dialect($database);

        $setClauses = [];
        $bindings = [];
        foreach ($data as $column => $value) {
            $param = ':set_' . $column;
            $setClauses[] = $dialect->quoteIdentifier($column) . ' = ' . $param;
            $bindings[$param] = $value;
        }

        $sql = sprintf(
            'UPDATE %s SET %s %s',
            $dialect->quoteTable($table),
            implode(', ', $setClauses),
            ltrim($terms),
        );

        $statement = $pdo->prepare($sql);

        try {
            foreach ($bindings as $param => $value) {
                $statement->bindValue($param, $value, $this->pdoType($value));
            }
            foreach ($params as $key => $value) {
                $paramName = str_starts_with($key, ':') ? $key : ':' . $key;
                $statement->bindValue($paramName, $value, $this->pdoType($value));
            }
            $this->connections->executeTimed($statement, $sql, $database);
            $affected = $statement->rowCount();
        } finally {
            $statement->closeCursor();
        }

        return $affected;
    }

    /**
     * Perform an atomic column update using col = col + :amount.
     *
     * This is a single-statement operation — no preliminary read —
     * suitable for counters, balances, and sequential fields.
     *
     * @param array<string,mixed> $params
     */
    public function atomicUpdate(
        string $table,
        string $column,
        int|float $amount,
        string $terms,
        array $params = [],
        string $database = 'default',
    ): int {
        if ($params === []) {
            $params = [];
        }

        $pdo = $this->connections->getConnection($database);
        $dialect = $this->connections->dialect($database);

        $paramAmount = ':atomic_amount';
        $setClause = $dialect->quoteIdentifier($column) . ' = ' . $dialect->quoteIdentifier($column) . ' + ' . $paramAmount;

        $sql = sprintf(
            'UPDATE %s SET %s %s',
            $dialect->quoteTable($table),
            $setClause,
            ltrim($terms),
        );

        $statement = $pdo->prepare($sql);

        try {
            $statement->bindValue($paramAmount, $amount, $this->pdoType($amount));
            foreach ($params as $key => $value) {
                $paramName = str_starts_with($key, ':') ? $key : ':' . $key;
                $statement->bindValue($paramName, $value, $this->pdoType($value));
            }
            $this->connections->executeTimed($statement, $sql, $database);
            $affected = $statement->rowCount();
        } finally {
            $statement->closeCursor();
        }

        return $affected;
    }

    private function pdoType(mixed $value): int {
        return match (true) {
            is_int($value) => PDO::PARAM_INT,
            is_bool($value) => PDO::PARAM_BOOL,
            $value === null => PDO::PARAM_NULL,
            default => PDO::PARAM_STR,
        };
    }
}
