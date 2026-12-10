<?php

declare(strict_types=1);

namespace Mammu\Database;

use InvalidArgumentException;
use PDO;

final class Create {
    public function __construct(
        private readonly ConnectionManager $connections,
    ) {
    }

    /**
     * @param array<string, mixed> $data
     */
    public function insert(string $table, array $data, string $database = 'default'): string|false {
        if ($data === []) {
            throw new InvalidArgumentException('Insert payload cannot be empty');
        }

        $pdo = $this->connections->getConnection($database);
        $dialect = $this->connections->dialect($database);

        $columns = array_keys($data);
        $quotedColumns = implode(', ', array_map(
            static fn (string $col): string => $dialect->quoteIdentifier($col),
            $columns,
        ));
        $placeholders = implode(', ', array_map(
            static fn (string $col): string => ':' . $col,
            $columns,
        ));

        $sql = sprintf(
            'INSERT INTO %s (%s) VALUES (%s)',
            $dialect->quoteTable($table),
            $quotedColumns,
            $placeholders,
        );

        $statement = $pdo->prepare($sql);

        try {
            foreach ($data as $column => $value) {
                $statement->bindValue(':' . $column, $value, $this->pdoType($value));
            }
            $this->connections->executeTimed($statement, $sql, $database);
            $lastId = $pdo->lastInsertId();
        } finally {
            $statement->closeCursor();
        }

        return $lastId;
    }

    /**
     * @param list<array<string, mixed>> $rows
     */
    public function batch(string $table, array $rows, string $database = 'default', int $chunkSize = 500): int {
        if ($rows === []) {
            return 0;
        }

        $pdo = $this->connections->getConnection($database);
        $dialect = $this->connections->dialect($database);
        $columns = array_keys($rows[0]);
        $quotedColumns = implode(', ', array_map(
            static fn (string $col): string => $dialect->quoteIdentifier($col),
            $columns,
        ));
        $inserted = 0;

        foreach (array_chunk($rows, max(1, $chunkSize)) as $chunk) {
            $rowPlaceholders = [];
            $bindings = [];

            foreach ($chunk as $rowIndex => $row) {
                $placeholders = [];
                foreach ($columns as $colIndex => $column) {
                    $param = ':p_' . $rowIndex . '_' . $colIndex;
                    $placeholders[] = $param;
                    $bindings[$param] = $row[$column] ?? null;
                }
                $rowPlaceholders[] = '(' . implode(', ', $placeholders) . ')';
            }

            $sql = sprintf(
                'INSERT INTO %s (%s) VALUES %s',
                $dialect->quoteTable($table),
                $quotedColumns,
                implode(', ', $rowPlaceholders),
            );

            $statement = $pdo->prepare($sql);

            try {
                foreach ($bindings as $param => $value) {
                    $statement->bindValue($param, $value, $this->pdoType($value));
                }
                $this->connections->executeTimed($statement, $sql, $database);
                $inserted += $statement->rowCount();
            } finally {
                $statement->closeCursor();
            }
        }

        return $inserted;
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
