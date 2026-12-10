<?php

declare(strict_types=1);

namespace Mammu\Database;

use PDO;

final class Delete {
    public function __construct(
        private readonly ConnectionManager $connections,
    ) {
    }

    /**
     * @param array<string, mixed> $params
     */
    public function delete(
        string $table,
        string $terms,
        array $params = [],
        string $database = 'default',
    ): int {
        $pdo = $this->connections->getConnection($database);
        $dialect = $this->connections->dialect($database);

        $sql = sprintf(
            'DELETE FROM %s %s',
            $dialect->quoteTable($table),
            ltrim($terms),
        );

        $statement = $pdo->prepare($sql);

        try {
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
