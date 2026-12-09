<?php

declare(strict_types=1);

namespace Mammu\Monitor;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use Mammu\Database\Dialect\DialectInterface;
use PDO;
use PDOException;
use RuntimeException;

/**
 * Deletes old raw monitor rows in portable batches.
 *
 * It only uses the dialect `topClause`/`limitOffsetClause` (never
 * `DELETE ... LIMIT`, which not every driver supports).
 */
final class Pruner {
    /** Raw tables with `id` and `ts` columns (also used by the Rollup). */
    public const RAW_TABLES = [
        'mammu_monitor_requests',
        'mammu_monitor_queries',
        'mammu_monitor_exceptions',
        'mammu_monitor_external',
        ...MonitorSchema::EXECUTION_TABLES,
    ];

    /** Ceiling: raw rows never exceed 4 x rawDays, even with the rollup stopped. */
    public const HARD_CEILING_FACTOR = 4;

    /** Ceiling of rawDays (avoids overflow in `rawDays * 4`). */
    public const MAX_RAW_DAYS = 36500;

    private const FORMAT = 'Y-m-d H:i:s';

    private readonly int $batchSize;

    /**
     * @param PDO              $pdo         monitor database connection
     * @param DialectInterface $dialect     dialect of that database (TOP/LIMIT, quoting, dates)
     * @param int              $batchSize   rows per batch (minimum 1)
     * @param int              $pauseMicros pause between batches (µs), to spare the database
     */
    public function __construct(
        private readonly PDO $pdo,
        private readonly DialectInterface $dialect,
        int $batchSize = 5000,
        private readonly int $pauseMicros = 10000,
    ) {
        $this->batchSize = max(1, $batchSize);
    }

    /**
     * Raw tables present in this installation.
     *
     * The old HTTP-only schema keeps working before the explicit CLI install.
     *
     * @return list<string>
     * @throws RuntimeException when only part of the execution schema exists
     * @throws PDOException     on any failure other than a missing table
     */
    public static function rawTables(PDO $pdo, DialectInterface $dialect): array {
        $installed = [];

        foreach (MonitorSchema::EXECUTION_TABLES as $table) {
            try {
                $stmt = $pdo->query(
                    'SELECT COUNT(*) FROM ' . $dialect->quoteIdentifier($table) . ' WHERE 1 = 0',
                );
                $stmt->closeCursor();
                $installed[] = $table;
            } catch (PDOException $e) {
                if (!MissingTable::matches($e)) {
                    throw $e;
                }
            }
        }

        if ($installed !== [] && count($installed) !== count(MonitorSchema::EXECUTION_TABLES)) {
            throw new RuntimeException('Incomplete CLI schema: run monitor:install.');
        }

        return $installed === []
            ? array_values(array_diff(self::RAW_TABLES, MonitorSchema::EXECUTION_TABLES))
            : self::RAW_TABLES;
    }

    /**
     * Deletes raw rows with `ts < now - rawDays`, never past the rollup
     * watermark, but always below the ceiling `now - 4 x rawDays` (a stopped
     * rollup must not grow the raw tables without limit).
     *
     * Effective cutoff = max(min(now - rawDays, watermark), now - 4 x rawDays).
     * A watermark read failure (other than a missing table) propagates without
     * deleting anything.
     *
     * @return int total deleted rows
     * @throws InvalidArgumentException `$rawDays` outside 1..MAX_RAW_DAYS
     * @throws PDOException             database failure
     */
    public function pruneRaw(DateTimeImmutable $now, int $rawDays): int {
        if ($rawDays < 1) {
            throw new InvalidArgumentException('Invalid rawDays: provide an integer >= 1.');
        }

        if ($rawDays > self::MAX_RAW_DAYS) {
            throw new InvalidArgumentException(
                'Invalid rawDays: provide an integer between 1 and ' . self::MAX_RAW_DAYS . '.',
            );
        }

        $utc = new DateTimeZone('UTC');
        $cutoff = $now->setTimezone($utc)->modify('-' . $rawDays . ' days')->format(self::FORMAT);

        $watermark = (new Watermark($this->pdo, $this->dialect))->read();

        if ($watermark !== null && $watermark < $cutoff) {
            $cutoff = $watermark;
        }

        $ceiling = $now->setTimezone($utc)
            ->modify('-' . ($rawDays * self::HARD_CEILING_FACTOR) . ' days')->format(self::FORMAT);

        if ($cutoff < $ceiling) {
            $cutoff = $ceiling;
        }

        $total = 0;

        foreach (self::rawTables($this->pdo, $this->dialect) as $table) {
            $total += $this->pruneTable($table, $cutoff);
        }

        return $total;
    }

    /**
     * Deletes hourly aggregates with `bucket_hour < now - aggregateDays`
     * (the table is small, so it runs in one statement).
     *
     * @return int deleted rows
     * @throws InvalidArgumentException `$aggregateDays` < 1
     * @throws PDOException             database failure
     */
    public function pruneAggregates(DateTimeImmutable $now, int $aggregateDays): int {
        if ($aggregateDays < 1) {
            throw new InvalidArgumentException('Invalid aggregateDays: provide an integer >= 1.');
        }

        $cutoff = $now->setTimezone(new DateTimeZone('UTC'))
            ->modify('-' . $aggregateDays . ' days')->format(self::FORMAT);

        $stmt = $this->pdo->prepare(
            'DELETE FROM ' . $this->dialect->quoteIdentifier('mammu_monitor_rollups')
            . ' WHERE ' . $this->dialect->quoteIdentifier('bucket_hour') . ' < :cutoff',
        );
        $stmt->execute([':cutoff' => SqlDate::bind($cutoff, $this->dialect)]);

        return $stmt->rowCount();
    }

    private function pruneTable(string $table, string $cutoff): int {
        $quotedTable = $this->dialect->quoteIdentifier($table);
        $id = $this->dialect->quoteIdentifier('id');
        $ts = $this->dialect->quoteIdentifier('ts');

        $select = $this->pdo->prepare(
            'SELECT ' . $this->dialect->topClause($this->batchSize, null) . $id
            . " FROM {$quotedTable} WHERE {$ts} < :cutoff ORDER BY {$id}"
            . $this->dialect->limitOffsetClause($this->batchSize, null),
        );
        $delete = $this->pdo->prepare(
            "DELETE FROM {$quotedTable} WHERE {$ts} < :cutoff AND {$id} <= :lastId",
        );

        $boundCutoff = SqlDate::bind($cutoff, $this->dialect);
        $total = 0;

        while (true) {
            $select->execute([':cutoff' => $boundCutoff]);
            $ids = $select->fetchAll(PDO::FETCH_COLUMN);
            $select->closeCursor();

            if ($ids === []) {
                break;
            }

            $delete->execute([':cutoff' => $boundCutoff, ':lastId' => end($ids)]);
            $total += $delete->rowCount();

            if ($this->pauseMicros > 0) {
                usleep($this->pauseMicros);
            }
        }

        return $total;
    }
}
