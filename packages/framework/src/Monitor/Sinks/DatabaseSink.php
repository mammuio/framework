<?php

declare(strict_types=1);

namespace Mammu\Monitor\Sinks;

use Closure;
use InvalidArgumentException;
use Mammu\Database\Dialect\DialectFactory;
use Mammu\Database\Dialect\DialectInterface;
use Mammu\Monitor\Config;
use Mammu\Monitor\Connection;
use Mammu\Monitor\MonitorSchema;
use Mammu\Monitor\SqlDate;
use PDO;
use PDOException;
use RuntimeException;
use Throwable;

/**
 * Writes monitor batches into the database: one transaction and one
 * multi-row INSERT per chunk. Uses the dedicated monitor connection, never the
 * application connection manager.
 */
final class DatabaseSink implements SinkInterface {
    /** Batch key => table. */
    private const TABLES = [
        'executions' => 'mammu_monitor_executions',
        'executionQueries' => 'mammu_monitor_execution_queries',
        'executionExceptions' => 'mammu_monitor_execution_exceptions',
        'executionExternal' => 'mammu_monitor_execution_external',
        'requests' => 'mammu_monitor_requests',
        'queries' => 'mammu_monitor_queries',
        'exceptions' => 'mammu_monitor_exceptions',
        'external' => 'mammu_monitor_external',
    ];

    private string $database;
    private ?PDO $pdo = null;
    private ?DialectInterface $resolvedDialect = null;

    /**
     * @param array<string, mixed> $dbConfigs
     * @param Closure|null         $pdoResolver Test seam; defaults to Connection::open().
     */
    public function __construct(
        private readonly Config $config,
        private readonly array $dbConfigs = [],
        private readonly ?Closure $pdoResolver = null,
        ?string $database = null,
        private readonly ?DialectInterface $dialect = null,
    ) {
        $this->database = $database ?? $config->database();
    }

    /**
     * Rows per INSERT: respects the ~2100 parameter ceiling and SQL Server's
     * 1000-row limit with margin.
     */
    public static function rowsPerStatement(int $columns): int {
        return max(1, min(1000, intdiv(2000, max(1, $columns))));
    }

    /**
     * Writes the batch in a single transaction; any failure rolls everything
     * back and propagates.
     *
     * @param array<string, list<array<string, mixed>>> $batch
     * @throws InvalidArgumentException unknown batch key
     * @throws PDOException            write failure (everything is rolled back)
     */
    public function write(array $batch): void {
        foreach (array_keys($batch) as $key) {
            if (!isset(self::TABLES[$key])) {
                throw new InvalidArgumentException(sprintf("Unknown batch key: '%s'.", $key));
            }
        }

        $pdo = $this->pdo();
        $dialect = $this->dialect();

        $pdo->beginTransaction();

        try {
            foreach ($batch as $key => $rows) {
                $this->insertRows($pdo, $dialect, self::TABLES[$key], $rows);
            }

            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            throw $e;
        }
    }

    /**
     * Indicates whether the monitor tables exist in the configured database.
     *
     * @throws PDOException query failure
     */
    public function schemaInstalled(): bool {
        $tables = $this->pdo()
            ->query($this->dialect()->listTablesQuery())
            ->fetchAll(PDO::FETCH_COLUMN);

        $tables = array_map('strtolower', array_map('strval', $tables));

        foreach (MonitorSchema::TABLES as $table) {
            if (!in_array($table, $tables, true)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param list<array<string, mixed>> $rows
     */
    private function insertRows(PDO $pdo, DialectInterface $dialect, string $table, array $rows): void {
        if ($rows === []) {
            return;
        }

        $columns = [];
        foreach ($rows as $row) {
            foreach (array_keys($row) as $column) {
                $columns[$column] = true;
            }
        }
        $columns = array_map('strval', array_keys($columns));

        $quotedColumns = implode(', ', array_map([$dialect, 'quoteIdentifier'], $columns));
        $group = '(' . implode(', ', array_fill(0, count($columns), '?')) . ')';

        foreach (array_chunk($rows, self::rowsPerStatement(count($columns))) as $chunk) {
            $sql = 'INSERT INTO ' . $dialect->quoteIdentifier($table) . ' (' . $quotedColumns . ') VALUES '
                . implode(', ', array_fill(0, count($chunk), $group));

            $values = [];
            foreach ($chunk as $row) {
                foreach ($columns as $column) {
                    $value = $row[$column] ?? null;

                    if ($column === 'ts' && is_string($value)) {
                        $value = SqlDate::bind($value, $dialect);
                    }

                    $values[] = $value;
                }
            }

            $pdo->prepare($sql)->execute($values);
        }
    }

    private function pdo(): PDO {
        if ($this->pdo !== null) {
            return $this->pdo;
        }

        if ($this->pdoResolver !== null) {
            $pdo = ($this->pdoResolver)();

            if (!$pdo instanceof PDO) {
                throw new RuntimeException('The monitor PDO resolver must return a PDO instance.');
            }

            return $this->pdo = $pdo;
        }

        return $this->pdo = Connection::open($this->config, $this->dbConfigs, $this->database);
    }

    private function dialect(): DialectInterface {
        if ($this->dialect !== null) {
            return $this->dialect;
        }

        if ($this->resolvedDialect !== null) {
            return $this->resolvedDialect;
        }

        $dbConfig = $this->dbConfigs[$this->database] ?? null;

        if (!is_array($dbConfig)) {
            throw new RuntimeException(sprintf("Database '%s' not found in db configuration.", $this->database));
        }

        return $this->resolvedDialect = DialectFactory::fromConfig($dbConfig);
    }
}
