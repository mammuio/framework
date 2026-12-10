<?php

declare(strict_types=1);

namespace Mammu\Database;

use PDO;

final class Read {
    public function __construct(
        private readonly ConnectionManager $connections,
    ) {
    }

    /**
     * @param array<string, mixed> $params
     * @return list<array<string, mixed>>
     */
    public function select(
        string $table,
        ?string $terms = null,
        array $params = [],
        string $columns = '*',
        string $database = 'default',
    ): array {
        $dialect = $this->connections->dialect($database);
        $sql = sprintf('SELECT %s FROM %s', $columns, $dialect->quoteTable($table));
        if ($terms !== null && trim($terms) !== '') {
            $sql .= ' ' . ltrim($terms);
        }

        return $this->raw($sql, $params, $database);
    }

    /**
     * @param array<string|int, mixed> $params
     * @return list<array<string, mixed>>
     */
    public function raw(string $query, array $params = [], string $database = 'default'): array {
        $pdo = $this->connections->getConnection($database);
        $statement = $pdo->prepare($query);

        try {
            foreach ($params as $key => $value) {
                $paramName = is_int($key) ? $key + 1 : (str_starts_with($key, ':') ? $key : ':' . $key);
                $statement->bindValue($paramName, $value, $this->pdoType($value));
            }

            $this->connections->executeTimed($statement, $query, $database);
            /** @var list<array<string, mixed>> $rows */
            $rows = $statement->fetchAll(PDO::FETCH_ASSOC);
        } finally {
            $statement->closeCursor();
        }

        return $rows;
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
