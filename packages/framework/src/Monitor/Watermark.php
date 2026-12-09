<?php

declare(strict_types=1);

namespace Mammu\Monitor;

use DateTimeImmutable;
use DateTimeZone;
use Mammu\Database\Dialect\DialectInterface;
use Mammu\Database\Dialect\SqlServerDialect;
use PDO;
use PDOException;
use Throwable;

/**
 * Rollup watermark (UTC, `Y-m-d H:i:s`) stored in `mammu_monitor_state`.
 *
 * The write is portable (no vendor upsert): UPDATE and, when the key does not
 * exist, INSERT. Inside a caller transaction the INSERT runs in a savepoint,
 * because PostgreSQL aborts the whole transaction on a duplicate key.
 */
final class Watermark {
    /** Key (`name`) of the watermark in `mammu_monitor_state`. */
    public const NAME = 'rollup_watermark';
    private const TABLE = 'mammu_monitor_state';
    private const FORMAT = 'Y-m-d H:i:s';
    private const SAVEPOINT = 'mammu_monitor_watermark';

    /**
     * @param PDO              $pdo     monitor database connection
     * @param DialectInterface $dialect dialect of that database (identifier quoting)
     */
    public function __construct(
        private readonly PDO $pdo,
        private readonly DialectInterface $dialect,
    ) {
    }

    /**
     * Value validated by round-trip, or null when the key does not exist, the
     * value is invalid or the state table is missing.
     *
     * @throws PDOException any other read failure (connection, permissions):
     *                      callers must stop instead of guessing a starting point
     */
    public function read(): ?string {
        try {
            $value = $this->fetchValue();
        } catch (PDOException $e) {
            if (MissingTable::matches($e)) {
                return null;
            }
            throw $e;
        }

        if (!is_string($value)) {
            return null;
        }

        $parsed = DateTimeImmutable::createFromFormat(
            '!' . self::FORMAT,
            $value,
            new DateTimeZone('UTC'),
        );

        return ($parsed !== false && $parsed->format(self::FORMAT) === $value) ? $value : null;
    }

    /**
     * Inserts or updates the key. Joins the open transaction when there is one;
     * otherwise opens its own.
     *
     * @param string $value `Y-m-d H:i:s` in UTC (end of the last aggregated hour)
     * @throws PDOException database failure
     */
    public function write(string $value): void {
        $own = !$this->pdo->inTransaction();

        if ($own) {
            $this->pdo->beginTransaction();
        }

        try {
            if (!$this->update($value) && $this->fetchValue() === false) {
                $this->insertAfterMiss($value, $own);
            }

            if ($own) {
                $this->pdo->commit();
            }
        } catch (Throwable $e) {
            if ($own && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }

            throw $e;
        }
    }

    /**
     * Inserts the missing key; a race with another writer falls back to UPDATE.
     *
     * @param bool $own whether this call owns the transaction (and the savepoint
     *                  therefore is unnecessary)
     */
    private function insertAfterMiss(string $value, bool $own): void {
        // In the caller's transaction the INSERT runs in a savepoint: in
        // PostgreSQL an error aborts the whole transaction (25P02) and the
        // UPDATE below would fail. On SQL Server (different savepoint syntax)
        // the error is assumed not to abort the transaction; that assumption is
        // not validated on a real server and only holds without XACT_ABORT ON.
        $savepoint = !$own && !$this->dialect instanceof SqlServerDialect;

        if ($savepoint) {
            $this->pdo->exec('SAVEPOINT ' . self::SAVEPOINT);
        }

        try {
            $this->insert($value);
        } catch (PDOException $e) {
            if ($savepoint) {
                $this->pdo->exec('ROLLBACK TO SAVEPOINT ' . self::SAVEPOINT);
            }

            // Race: another writer inserted the key between SELECT and INSERT.
            if ($own || !$this->update($value)) {
                throw $e;
            }

            return;
        }

        if ($savepoint) {
            $this->pdo->exec('RELEASE SAVEPOINT ' . self::SAVEPOINT);
        }
    }

    private function fetchValue(): mixed {
        $stmt = $this->pdo->prepare(
            'SELECT ' . $this->dialect->quoteIdentifier('value')
            . ' FROM ' . $this->dialect->quoteIdentifier(self::TABLE)
            . ' WHERE ' . $this->dialect->quoteIdentifier('name') . ' = :n',
        );
        $stmt->execute([':n' => self::NAME]);

        return $stmt->fetchColumn();
    }

    private function update(string $value): bool {
        $stmt = $this->pdo->prepare(
            'UPDATE ' . $this->dialect->quoteIdentifier(self::TABLE)
            . ' SET ' . $this->dialect->quoteIdentifier('value') . ' = :v'
            . ' WHERE ' . $this->dialect->quoteIdentifier('name') . ' = :n',
        );
        $stmt->execute([':v' => $value, ':n' => self::NAME]);

        return $stmt->rowCount() > 0;
    }

    private function insert(string $value): void {
        $stmt = $this->pdo->prepare(
            'INSERT INTO ' . $this->dialect->quoteIdentifier(self::TABLE)
            . ' (' . $this->dialect->quoteIdentifier('name') . ', ' . $this->dialect->quoteIdentifier('value') . ')'
            . ' VALUES (:n, :v)',
        );
        $stmt->execute([':n' => self::NAME, ':v' => $value]);
    }
}
