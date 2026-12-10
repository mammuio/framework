<?php

declare(strict_types=1);

namespace Mammu\Database;

use InvalidArgumentException;
use Mammu\Database\Dialect\DialectFactory;
use Mammu\Database\Dialect\DialectInterface;
use Mammu\Database\Dialect\MySqlDialect;
use Mammu\Database\Dialect\PostgreSqlDialect;
use Mammu\Database\Dialect\SqliteDialect;
use Mammu\Foundation\ConfigRepository;
use Mammu\Runtime\ResettableInterface;
use PDO;
use PDOException;
use PDOStatement;
use Mammu\Monitor\Monitor;
use RuntimeException;
use Throwable;
use WeakMap;

/**
 * Worker-scoped PDO connection manager with explicit per-request transaction cleanup and connection validation.
 */
final class ConnectionManager implements ResettableInterface {
    /** @var array<string, PDO> */
    private array $connections = [];

    /** @var array<string, list<string>> */
    private array $tablesCache = [];

    /** @var array<string, array<string, list<array<string, mixed>>>> */
    private array $columnsCache = [];

    /** @var WeakMap<PDO, float> */
    private WeakMap $validatedAt;

    public function __construct(
        private readonly ConfigRepository $config,
    ) {
        $this->validatedAt = new WeakMap();
    }

    private ?Monitor $monitor = null;

    /** Liga a telemetria de queries (Mammu Monitor). Sem monitor, nada é medido. */
    public function setMonitor(?Monitor $monitor): void {
        $this->monitor = $monitor;
    }

    /** Executa o statement medindo a duração e registrando a query no Monitor (mesmo se falhar). */
    public function executeTimed(PDOStatement $statement, string $sql, string $database = 'default'): void {
        $start = $this->monitor?->queryStart();
        try {
            $statement->execute();
        } finally {
            $this->monitor?->queryEnd($start, $sql, $database);
        }
    }

    public function getConnection(string $database = 'default'): PDO {
        if (isset($this->connections[$database])) {
            return $this->connections[$database];
        }

        $dbConfig = $this->databaseConfig($database);
        $username = $dbConfig['username'] ?? $dbConfig['user'] ?? null;
        $password = $dbConfig['password'] ?? $dbConfig['pass'] ?? null;

        [$dsn, $extras] = $this->connectionParameters($dbConfig);

        try {
            $pdo = new PDO(
                $dsn,
                is_string($username) ? $username : null,
                is_string($password) ? $password : null,
                $extras,
            );
        } catch (PDOException $e) {
            throw new RuntimeException(
                sprintf('Database connection "%s" failed: %s', $database, $e->getMessage()),
                (int) $e->getCode(),
                $e,
            );
        }

        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->connections[$database] = $pdo;

        return $pdo;
    }

    public function dialect(string $database = 'default'): DialectInterface {
        return DialectFactory::fromConfig($this->databaseConfig($database));
    }

    /**
     * @return list<string>
     */
    public function listTables(string $database = 'default', bool $refresh = false): array {
        if (!$refresh && isset($this->tablesCache[$database])) {
            return $this->tablesCache[$database];
        }

        $pdo = $this->getConnection($database);
        $dialect = $this->dialect($database);
        $statement = $pdo->query($dialect->listTablesQuery());

        if ($statement === false) {
            return [];
        }

        try {
            /** @var list<string> $tables */
            $tables = $statement->fetchAll(PDO::FETCH_COLUMN);
        } finally {
            $this->releaseCursor($statement);
        }

        $this->tablesCache[$database] = $tables;

        return $tables;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function getColumnsForTable(string $table, string $database = 'default'): array {
        if (isset($this->columnsCache[$database][$table])) {
            return $this->columnsCache[$database][$table];
        }

        $pdo = $this->getConnection($database);
        $dialect = $this->dialect($database);
        $statement = $pdo->prepare($dialect->columnsQuery($table));

        try {
            $statement->execute($dialect->columnsQueryParams($table));
            /** @var list<array<string, mixed>> $columns */
            $columns = $statement->fetchAll(PDO::FETCH_ASSOC);
        } finally {
            $this->releaseCursor($statement);
        }

        $this->columnsCache[$database][$table] = $columns;

        return $columns;
    }

    public function verifyTableExist(string $table, string $database = 'default'): bool {
        if (in_array($table, $this->listTables($database), true)) {
            return true;
        }

        return in_array($table, $this->listTables($database, true), true);
    }

    public function beginTransaction(string $database = 'default'): bool {
        return $this->getConnection($database)->beginTransaction();
    }

    public function commit(string $database = 'default'): bool {
        return $this->getConnection($database)->commit();
    }

    public function rollBack(string $database = 'default'): bool {
        return $this->getConnection($database)->rollBack();
    }

    public function inTransaction(string $database = 'default'): bool {
        return $this->getConnection($database)->inTransaction();
    }

    public function hasOpenTransaction(): bool {
        foreach ($this->connections as $pdo) {
            if ($pdo->inTransaction()) {
                return true;
            }
        }

        return false;
    }

    public function clearMetadataCache(): void {
        $this->tablesCache = [];
        $this->columnsCache = [];
    }

    public function validateConnections(): void {
        foreach ($this->connections as $database => $pdo) {
            $dbConfig = $this->databaseConfig($database);
            $policy = $dbConfig['lifecycle'] ?? [];
            $interval = is_array($policy) && isset($policy['validateEverySeconds'])
                ? (int) $policy['validateEverySeconds']
                : null;

            $now = microtime(true);
            if ($interval === null || ($interval > 0 && isset($this->validatedAt[$pdo]) && ($now - $this->validatedAt[$pdo]) < $interval)) {
                continue;
            }

            try {
                $stmt = $pdo->query('SELECT 1');
                if ($stmt instanceof PDOStatement) {
                    $stmt->closeCursor();
                }
                $this->validatedAt[$pdo] = $now;
            } catch (Throwable) {
                $this->disconnect($database);
            }
        }
    }

    public function cleanupConnections(): void {
        $this->rollbackAllOpenTransactions();
    }

    public function rollbackAllOpenTransactions(): void {
        foreach ($this->connections as $pdo) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
        }
    }

    public function disconnect(?string $database = null): void {
        if ($database === null) {
            $this->connections = [];
            $this->clearMetadataCache();

            return;
        }

        unset($this->connections[$database], $this->tablesCache[$database], $this->columnsCache[$database]);
    }

    public function reset(): void {
        $this->cleanupConnections();
    }

    private function releaseCursor(?PDOStatement $statement): void {
        if ($statement instanceof PDOStatement) {
            $statement->closeCursor();
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function databaseConfig(string $database): array {
        $dbConfig = $this->config->getSegments(['db', $database]);
        if (!is_array($dbConfig) || $dbConfig === []) {
            throw new RuntimeException(sprintf('Database configuration "%s" not found', $database));
        }

        /** @var array<string, mixed> $dbConfig */
        return $dbConfig;
    }

    /**
     * @param array<string, mixed> $config
     * @return array{0: string, 1: array<int, mixed>}
     */
    private function connectionParameters(array $config): array {
        $dialect = DialectFactory::fromConfig($config);
        $dsn = $dialect->buildDsn($config);
        $extras = is_array($config['extras'] ?? null) ? $config['extras'] : [];
        $policy = $config['lifecycle'] ?? [];

        if (!is_array($policy)) {
            throw new InvalidArgumentException('db.lifecycle must be an array');
        }

        $timeouts = $policy['timeouts'] ?? [];
        if (array_key_exists('timeouts', $policy) && !is_array($timeouts)) {
            throw new InvalidArgumentException('lifecycle.timeouts must be an array');
        }

        $isSqlite = $dialect instanceof SqliteDialect;
        $expectedKey = $isSqlite ? 'lockWaitSeconds' : 'connectSeconds';

        if (is_array($timeouts)) {
            foreach ($timeouts as $name => $seconds) {
                if ($name !== $expectedKey || !is_int($seconds) || $seconds < 1 || $seconds > 2147483) {
                    throw new InvalidArgumentException('Timeout incompatible with driver or out of range (1..2147483s)');
                }

                if ($isSqlite || $dialect instanceof MySqlDialect || $dialect instanceof PostgreSqlDialect) {
                    if (array_key_exists(PDO::ATTR_TIMEOUT, $extras)) {
                        throw new InvalidArgumentException('Duplicate timeout in lifecycle.timeouts and extras');
                    }
                    $extras[PDO::ATTR_TIMEOUT] = $seconds;
                } else {
                    $dsn .= ';LoginTimeout=' . $seconds;
                }
            }
        }

        /** @var array<int, mixed> $extras */
        return [$dsn, $extras];
    }
}
