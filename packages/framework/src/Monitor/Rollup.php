<?php

declare(strict_types=1);

namespace Mammu\Monitor;

use DateTimeImmutable;
use DateTimeZone;
use Exception;
use InvalidArgumentException;
use Mammu\Database\Dialect\DialectInterface;
use PDO;
use PDOException;
use Throwable;

/**
 * Aggregates complete hours from the raw tables into `mammu_monitor_rollups`.
 *
 * Idempotent: every hour is fully recomputed from the raw rows and replaces the
 * rows of that `bucket_hour` (DELETE + INSERT in one transaction); only then the
 * watermark advances. Aggregation runs in portable SQL (GROUP BY, SUM/CASE/MAX);
 * PHP only builds the key and encodes the histogram.
 */
final class Rollup {
    /** Margin after the end of the hour before aggregating it (requests still writing). */
    public const GRACE_SECONDS = 300;

    /**
     * Already processed hours recomputed on every run (late raw rows with a
     * `ts` up to 2 h before the watermark converge; older ones are lost).
     */
    public const REAGGREGATE_HOURS = 2;

    /** Maximum length of `metric_key` (varchar 191). */
    private const KEY_LENGTH = 191;

    private const FORMAT = 'Y-m-d H:i:s';
    private const TABLE = 'mammu_monitor_rollups';

    /** @var list<string> */
    private array $rawTables = [];

    /**
     * @param PDO              $pdo     monitor database connection (exception ERRMODE)
     * @param DialectInterface $dialect dialect of that database (quoting and dates)
     */
    private ?bool $hasClientErrors = null;

    public function __construct(
        private readonly PDO $pdo,
        private readonly DialectInterface $dialect,
    ) {
    }

    /**
     * Processes, in order, the complete hours since the watermark (or since the
     * oldest raw row hour), at most `$maxHours` per run.
     *
     * With a watermark, the last `REAGGREGATE_HOURS` processed hours are
     * recomputed first (late raw rows, e.g. a request started at 10:58 and
     * written at 11:06). Those hours do not count towards `$maxHours` nor
     * `hours`/`rows`; the watermark never goes back.
     *
     * A new hour failing with an integrity violation (SQLSTATE `23xxx`, e.g. a
     * duplicate key caused by the database collation) is rolled back and
     * skipped: the watermark advances in its own transaction, the hour counts
     * in `skipped` (and in `$maxHours`) and its raw rows stay until the prune.
     * Any other failure rolls back only that hour and propagates.
     *
     * @return array{hours: int, rows: int, watermark: ?string, reaggregated: int, skipped: int}
     * @throws InvalidArgumentException `$maxHours` < 1
     * @throws PDOException             database failure (other than an integrity violation)
     */
    public function run(DateTimeImmutable $now, int $maxHours = 48): array {
        if ($maxHours < 1) {
            throw new InvalidArgumentException('Invalid maxHours: provide an integer >= 1.');
        }

        $this->rawTables = Pruner::rawTables($this->pdo, $this->dialect);

        $utc = new DateTimeZone('UTC');
        $nowTs = $now->setTimezone($utc)->getTimestamp();
        $watermarker = new Watermark($this->pdo, $this->dialect);
        $watermark = $watermarker->read();
        $oldest = $this->oldestRawTs();

        $start = $watermark ?? $oldest;

        if ($start === null) {
            return [
                'hours' => 0,
                'rows' => 0,
                'watermark' => null,
                'reaggregated' => 0,
                'skipped' => 0,
            ];
        }

        $hour = $this->floorHour($start);
        $reaggregated = 0;

        if ($watermark !== null && $oldest !== null) {
            $reaggregated = $this->reaggregate($hour, $this->floorHour($oldest), $nowTs);
        }

        $hours = 0;
        $rows = 0;
        $skipped = 0;

        while ($hours + $skipped < $maxHours && $hour + 3600 + self::GRACE_SECONDS <= $nowTs) {
            $from = gmdate(self::FORMAT, $hour);
            $to = gmdate(self::FORMAT, $hour + 3600);

            $written = $this->processHour($from, $to, $watermarker);

            if ($written === null) {
                // Hour rolled back by an integrity violation: advance without it
                // (a failure here propagates).
                $watermarker->write($to);
                $skipped++;
            } else {
                $rows += $written;
                $hours++;
            }

            $watermark = $to;
            $hour += 3600;
        }

        return [
            'hours' => $hours,
            'rows' => $rows,
            'watermark' => $watermark,
            'reaggregated' => $reaggregated,
            'skipped' => $skipped,
        ];
    }

    /**
     * Recomputes the hours `[watermark − REAGGREGATE_HOURS, watermark)`, never
     * before the oldest raw hour nor before `now − 1 day` (rows newer than 1 day
     * are never deleted, because `rawDays >= 1`). An hour with no raw rows is
     * skipped so an aggregate whose raw rows were already pruned is not erased.
     * Does not write the watermark. An hour failing with an integrity violation
     * is rolled back and keeps its previous aggregate (not counted as
     * recomputed).
     *
     * @return int recomputed hours
     */
    private function reaggregate(int $watermarkHour, int $oldestHour, int $nowTs): int {
        // `now − 1 day` rounded UP to the full hour: the window always starts on
        // a full hour (otherwise it would write bucket_hour outside the hour and
        // count rows twice).
        $dayAgoHour = intdiv($nowTs - 86400 + 3599, 3600) * 3600;
        $start = max($watermarkHour - self::REAGGREGATE_HOURS * 3600, $oldestHour, $dayAgoHour);
        $count = 0;

        for ($hour = $start; $hour < $watermarkHour; $hour += 3600) {
            $from = gmdate(self::FORMAT, $hour);
            $to = gmdate(self::FORMAT, $hour + 3600);

            if (!$this->hasRawRows($from, $to)) {
                continue;
            }

            if ($this->processHour($from, $to, null) !== null) {
                $count++;
            }
        }

        return $count;
    }

    /** Indicates whether any raw table has a row in `[from, to)`. */
    private function hasRawRows(string $from, string $to): bool {
        foreach ($this->rawTables as $table) {
            $stmt = $this->pdo->prepare(
                'SELECT COUNT(*) FROM ' . $this->q($table)
                . ' WHERE ' . $this->q('ts') . ' >= :from AND ' . $this->q('ts') . ' < :to',
            );
            $stmt->execute([':from' => $this->bind($from), ':to' => $this->bind($to)]);
            $count = (int) $stmt->fetchColumn();
            $stmt->closeCursor();

            if ($count > 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * Recomputes one hour in its own transaction (and advances the watermark,
     * when given).
     *
     * @return int|null written rows, or null when the hour was rolled back by an
     *                  integrity violation while aggregating/writing (a failure
     *                  while writing the watermark propagates)
     */
    private function processHour(string $from, string $to, ?Watermark $watermarker): ?int {
        $this->pdo->beginTransaction();

        try {
            try {
                $records = [];

                foreach ($this->aggregators() as $aggregate) {
                    foreach ($aggregate($from, $to) as $record) {
                        $records[] = $record;
                    }
                }

                $records = $this->mergeByKey($records);

                $delete = $this->pdo->prepare(
                    'DELETE FROM ' . $this->q(self::TABLE) . ' WHERE ' . $this->q('bucket_hour') . ' = :h',
                );
                $delete->execute([':h' => $this->bind($from)]);

                if ($records !== []) {
                    $this->insert($from, $records);
                }
            } catch (PDOException $e) {
                if (!self::isIntegrityViolation($e)) {
                    throw $e;
                }

                $this->pdo->rollBack();

                return null;
            }

            $watermarker?->write($to);
            $this->pdo->commit();

            return count($records);
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }

            throw $e;
        }
    }

    /** SQLSTATE class 23 (`23000`, `23505`...): integrity violation. */
    private static function isIntegrityViolation(PDOException $e): bool {
        $state = (string) ($e->errorInfo[0] ?? $e->getCode());

        return str_starts_with($state, '23') || str_starts_with((string) $e->getCode(), '23');
    }

    /**
     * Aggregators per metric, executed inside each hour's transaction.
     * Each one receives the `[from, to)` range and returns records in the
     * `insert()` format. New metrics are added to this list.
     *
     * @return list<callable(string, string): list<array<string, mixed>>>
     */
    private function aggregators(): array {
        $aggregators = [
            fn (string $from, string $to): array => $this->aggregateRequests($from, $to),
            fn (string $from, string $to): array => $this->aggregateQueries($from, $to),
            fn (string $from, string $to): array => $this->aggregateExceptions($from, $to),
            fn (string $from, string $to): array => $this->aggregateExternal($from, $to),
        ];

        if (in_array('mammu_monitor_executions', $this->rawTables, true)) {
            $aggregators[] = fn (string $from, string $to): array => $this->aggregateCommands($from, $to);
            $aggregators[] = fn (string $from, string $to): array => $this->aggregateQueries(
                $from,
                $to,
                'mammu_monitor_execution_queries',
                'exec_query',
            );
            $aggregators[] = fn (string $from, string $to): array => $this->aggregateExceptions(
                $from,
                $to,
                'mammu_monitor_execution_exceptions',
                'exec_exception',
            );
            $aggregators[] = fn (string $from, string $to): array => $this->aggregateExternal(
                $from,
                $to,
                'mammu_monitor_execution_external',
                'exec_external',
            );
        }

        return $aggregators;
    }

    /**
     * `request` metric: groups by method and route.
     *
     * @return list<array<string, mixed>>
     */
    private function aggregateRequests(string $from, string $to): array {
        $method = $this->q('method');
        $route = $this->q('route');
        $status = $this->q('status');
        $ms = $this->q('duration_ms');
        $weight = $this->q('sample_weight');
        $ts = $this->q('ts');

        $sql = "SELECT {$method} AS m, {$route} AS r, SUM({$weight}) AS hits,"
            . " SUM(CASE WHEN {$status} >= 500 THEN {$weight} ELSE 0 END) AS errors,"
            . " SUM(CASE WHEN {$status} >= 400 AND {$status} < 500 THEN {$weight} ELSE 0 END) AS client_errors,"
            . " SUM({$weight} * {$ms}) AS sum_ms, MAX({$ms}) AS max_ms, MAX({$ts}) AS last_ts"
            . $this->histogramColumns($ms, $weight)
            . ' FROM ' . $this->q('mammu_monitor_requests')
            . " WHERE {$ts} >= :from AND {$ts} < :to"
            . " GROUP BY {$method}, {$route}";

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([':from' => $this->bind($from), ':to' => $this->bind($to)]);

        $records = [];

        while (($row = $stmt->fetch(PDO::FETCH_ASSOC)) !== false) {
            $records[] = [
                'metric' => 'request',
                'metric_key' => $row['m'] . ' ' . $row['r'],
                'hits' => (float) $row['hits'],
                'errors' => (float) $row['errors'],
                'client_errors' => (float) $row['client_errors'],
                'sum_ms' => (float) $row['sum_ms'],
                'max_ms' => (float) $row['max_ms'],
                'histogram' => $this->histogramFrom($row),
                'sample_text' => null,
                'last_ts' => $row['last_ts'],
            ];
        }

        $stmt->closeCursor();

        return $records;
    }

    /**
     * CLI metric separate from HTTP routes; same weights and histograms.
     *
     * @return list<array<string, mixed>>
     */
    private function aggregateCommands(string $from, string $to): array {
        $kind = $this->q('kind');
        $name = $this->q('name');
        $outcome = $this->q('outcome');
        $ms = $this->q('duration_ms');
        $weight = $this->q('sample_weight');
        $ts = $this->q('ts');

        $sql = "SELECT {$kind} AS kind, {$name} AS name, SUM({$weight}) AS hits,"
            . " SUM(CASE WHEN {$outcome} <> 'success' THEN {$weight} ELSE 0 END) AS errors,"
            . " SUM({$weight} * {$ms}) AS sum_ms, MAX({$ms}) AS max_ms, MAX({$ts}) AS last_ts"
            . $this->histogramColumns($ms, $weight)
            . ' FROM ' . $this->q('mammu_monitor_executions')
            . " WHERE {$kind} IN ('command', 'job') AND {$ts} >= :from AND {$ts} < :to"
            . " GROUP BY {$kind}, {$name}";

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([':from' => $this->bind($from), ':to' => $this->bind($to)]);

        $records = [];

        while (($row = $stmt->fetch(PDO::FETCH_ASSOC)) !== false) {
            $records[] = [
                'metric' => $row['kind'],
                'metric_key' => $row['name'],
                'hits' => (float) $row['hits'],
                'errors' => (float) $row['errors'],
                'sum_ms' => (float) $row['sum_ms'],
                'max_ms' => (float) $row['max_ms'],
                'histogram' => $this->histogramFrom($row),
                'sample_text' => null,
                'last_ts' => $row['last_ts'],
            ];
        }

        $stmt->closeCursor();

        return $records;
    }

    /**
     * `query` metric: groups by `sql_hash`; `sample_text` is the `sql_text` of
     * the lowest-id row of the hash in the hour.
     *
     * @return list<array<string, mixed>>
     */
    private function aggregateQueries(
        string $from,
        string $to,
        string $table = 'mammu_monitor_queries',
        string $metric = 'query',
    ): array {
        $hash = $this->q('sql_hash');
        $ms = $this->q('duration_ms');
        $weight = $this->q('sample_weight');
        $ts = $this->q('ts');

        $sql = "SELECT {$hash} AS k, MIN({$this->q('id')}) AS min_id, SUM({$weight}) AS hits,"
            . " SUM({$weight} * {$ms}) AS sum_ms, MAX({$ms}) AS max_ms, MAX({$ts}) AS last_ts"
            . $this->histogramColumns($ms, $weight)
            . ' FROM ' . $this->q($table)
            . " WHERE {$ts} >= :from AND {$ts} < :to GROUP BY {$hash}";
        $rows = $this->fetchGroups($sql, $from, $to);

        $texts = $this->sampleTexts($table, 'sql_text', array_column($rows, 'min_id'));

        $records = [];

        foreach ($rows as $row) {
            $records[] = [
                'metric' => $metric,
                'metric_key' => $row['k'],
                'hits' => (float) $row['hits'],
                'errors' => 0.0,
                'sum_ms' => (float) $row['sum_ms'],
                'max_ms' => (float) $row['max_ms'],
                'histogram' => $this->histogramFrom($row),
                'sample_text' => $texts[(int) $row['min_id']] ?? null,
                'last_ts' => $row['last_ts'],
            ];
        }

        return $records;
    }

    /**
     * `exception` metric: groups by class; the whole weight counts as errors and
     * `sample_text` is the message of the lowest-id row of the class in the hour.
     *
     * @return list<array<string, mixed>>
     */
    private function aggregateExceptions(
        string $from,
        string $to,
        string $table = 'mammu_monitor_exceptions',
        string $metric = 'exception',
    ): array {
        $class = $this->q('exception_class');
        $weight = $this->q('sample_weight');
        $ts = $this->q('ts');

        $sql = "SELECT {$class} AS k, MIN({$this->q('id')}) AS min_id, SUM({$weight}) AS hits, MAX({$ts}) AS last_ts"
            . ' FROM ' . $this->q($table)
            . " WHERE {$ts} >= :from AND {$ts} < :to GROUP BY {$class}";
        $rows = $this->fetchGroups($sql, $from, $to);

        $texts = $this->sampleTexts($table, 'message', array_column($rows, 'min_id'));

        $records = [];

        foreach ($rows as $row) {
            $records[] = [
                'metric' => $metric,
                'metric_key' => $row['k'],
                'hits' => (float) $row['hits'],
                'errors' => (float) $row['hits'],
                'sum_ms' => 0.0,
                'max_ms' => 0.0,
                'histogram' => Histogram::encode(Histogram::empty()),
                'sample_text' => $texts[(int) $row['min_id']] ?? null,
                'last_ts' => $row['last_ts'],
            ];
        }

        return $records;
    }

    /**
     * `external` metric: groups by kind and target (`metric_key = "<kind>:<target>"`).
     * Error = no status (transport failure) or status >= 500; 4xx does not count.
     *
     * @return list<array<string, mixed>>
     */
    private function aggregateExternal(
        string $from,
        string $to,
        string $table = 'mammu_monitor_external',
        string $metric = 'external',
    ): array {
        $kind = $this->q('kind');
        $target = $this->q('target');
        $status = $this->q('status');
        $ms = $this->q('duration_ms');
        $weight = $this->q('sample_weight');
        $ts = $this->q('ts');

        $sql = "SELECT {$kind} AS k, {$target} AS t, SUM({$weight}) AS hits,"
            . " SUM(CASE WHEN {$status} IS NULL OR {$status} >= 500 THEN {$weight} ELSE 0 END) AS errors,"
            . " SUM({$weight} * {$ms}) AS sum_ms, MAX({$ms}) AS max_ms, MAX({$ts}) AS last_ts"
            . $this->histogramColumns($ms, $weight)
            . ' FROM ' . $this->q($table)
            . " WHERE {$ts} >= :from AND {$ts} < :to"
            . " GROUP BY {$kind}, {$target}";

        $records = [];

        foreach ($this->fetchGroups($sql, $from, $to) as $row) {
            $records[] = [
                'metric' => $metric,
                'metric_key' => $row['k'] . ':' . $row['t'],
                'hits' => (float) $row['hits'],
                'errors' => (float) $row['errors'],
                'sum_ms' => (float) $row['sum_ms'],
                'max_ms' => (float) $row['max_ms'],
                'histogram' => $this->histogramFrom($row),
                'sample_text' => null,
                'last_ts' => $row['last_ts'],
            ];
        }

        return $records;
    }

    /**
     * Runs a grouping over `[from, to)` and returns every row.
     *
     * @return list<array<string, mixed>>
     */
    private function fetchGroups(string $sql, string $from, string $to): array {
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([':from' => $this->bind($from), ':to' => $this->bind($to)]);

        $rows = [];

        while (($row = $stmt->fetch(PDO::FETCH_ASSOC)) !== false) {
            // Aliases may come back uppercase depending on the driver.
            $rows[] = array_change_key_case($row, CASE_LOWER);
        }

        $stmt->closeCursor();

        return $rows;
    }

    /**
     * Texts of the lowest-id rows, without `MAX()` over a text column (not
     * portable): fetched by `id IN (...)` in chunks of at most 500 ids.
     *
     * @param list<mixed> $ids
     * @return array<int, string|null> id => text
     */
    private function sampleTexts(string $table, string $column, array $ids): array {
        $texts = [];

        foreach (array_chunk(array_map('intval', $ids), 500) as $chunk) {
            $marks = implode(', ', array_fill(0, count($chunk), '?'));
            $stmt = $this->pdo->prepare(
                'SELECT ' . $this->q('id') . ', ' . $this->q($column)
                . ' FROM ' . $this->q($table) . ' WHERE ' . $this->q('id') . " IN ({$marks})",
            );
            $stmt->execute($chunk);

            while (($row = $stmt->fetch(PDO::FETCH_NUM)) !== false) {
                $texts[(int) $row[0]] = $row[1] === null ? null : (string) $row[1];
            }

            $stmt->closeCursor();
        }

        return $texts;
    }

    /**
     * Columns `h0..h9` with `Σ weight` per `Histogram::EDGES` bucket: the first
     * bucket has no lower bound and the last has no upper bound. The edges are
     * integer constants of the class (not external input), so they are inlined.
     */
    private function histogramColumns(string $ms, string $weight): string {
        $edges = array_map('intval', Histogram::EDGES);
        $sql = '';

        for ($i = 0, $n = Histogram::bucketCount(); $i < $n; $i++) {
            $conditions = [];

            if ($i > 0) {
                $conditions[] = "{$ms} >= " . $edges[$i - 1];
            }

            if ($i < $n - 1) {
                $conditions[] = "{$ms} < " . $edges[$i];
            }

            $sql .= ', SUM(CASE WHEN ' . implode(' AND ', $conditions) . " THEN {$weight} ELSE 0 END) AS h{$i}";
        }

        return $sql;
    }

    /**
     * Histogram encoded from the `h0..h9` columns (decimals may come as strings).
     *
     * @param array<string, mixed> $row
     */
    private function histogramFrom(array $row): string {
        $counts = [];

        for ($i = 0, $n = Histogram::bucketCount(); $i < $n; $i++) {
            $counts[] = (float) ($row["h{$i}"] ?? $row["H{$i}"] ?? 0);
        }

        return Histogram::encode($counts);
    }

    /**
     * Truncates `metric_key` and merges records that end up with the same
     * `(metric, metric_key)` key — otherwise the hour PK would collide and the
     * rollup would stall. The comparison ignores case and trailing spaces (like
     * common collations); the stored key is the lowest spelling in binary order
     * (driver-independent). Adds hits/errors/sum_ms and histograms; takes the
     * maximum max_ms and last_ts; sample_text = first non-null in input order.
     *
     * @param list<array<string, mixed>> $records
     * @return list<array<string, mixed>>
     */
    private function mergeByKey(array $records): array {
        $merged = [];

        foreach ($records as $record) {
            $record['metric_key'] = mb_substr((string) $record['metric_key'], 0, self::KEY_LENGTH, 'UTF-8');
            $record['last_ts'] = $this->normalizeTs($record['last_ts']);

            // Key without case and trailing spaces: case-insensitive and PAD
            // SPACE collations would treat both spellings as the same PK key.
            // The lowest spelling in binary order wins: the GROUP BY row order
            // varies by driver.
            $id = $record['metric'] . "\0" . mb_strtolower(rtrim($record['metric_key']), 'UTF-8');

            if (!isset($merged[$id])) {
                $merged[$id] = $record;
                continue;
            }

            $target = &$merged[$id];

            if (strcmp($record['metric_key'], $target['metric_key']) < 0) {
                $target['metric_key'] = $record['metric_key'];
            }

            $target['hits'] += $record['hits'];
            $target['errors'] += $record['errors'];
            $target['client_errors'] = ($target['client_errors'] ?? 0.0) + ($record['client_errors'] ?? 0.0);
            $target['sum_ms'] += $record['sum_ms'];
            $target['max_ms'] = max($target['max_ms'], $record['max_ms']);
            $target['histogram'] = Histogram::encode(
                Histogram::merge(
                    Histogram::decode($target['histogram']),
                    Histogram::decode($record['histogram']),
                ),
            );
            $target['sample_text'] ??= $record['sample_text'];

            if ($record['last_ts'] !== null
                && ($target['last_ts'] === null || $record['last_ts'] > $target['last_ts'])) {
                $target['last_ts'] = $record['last_ts'];
            }

            unset($target);
        }

        return array_values($merged);
    }

    /**
     * Writes the hour records. Numbers use a fixed scale (no scientific
     * notation, which SQL Server does not convert to decimal).
     *
     * @param list<array<string, mixed>> $records
     */
    private function insert(string $bucketHour, array $records): void {
        $columns = [
            'bucket_hour',
            'metric',
            'metric_key',
            'hits',
            'errors',
            'client_errors',
            'sum_ms',
            'max_ms',
            'histogram',
            'sample_text',
            'last_ts',
        ];

        // Installations that have not applied the client_errors migration yet keep rolling up without it.
        if (!$this->hasClientErrors()) {
            $columns = array_values(array_diff($columns, ['client_errors']));
        }

        $stmt = $this->pdo->prepare(
            'INSERT INTO ' . $this->q(self::TABLE)
            . ' (' . implode(', ', array_map(fn (string $column): string => $this->q($column), $columns)) . ')'
            . ' VALUES (:' . implode(', :', $columns) . ')',
        );

        foreach ($records as $record) {
            $params = [
                ':bucket_hour' => $this->bind($bucketHour),
                ':metric' => $record['metric'],
                ':metric_key' => mb_substr((string) $record['metric_key'], 0, self::KEY_LENGTH, 'UTF-8'),
                ':hits' => $this->decimal($record['hits'], 4),
                ':errors' => $this->decimal($record['errors'], 4),
                ':client_errors' => $this->decimal($record['client_errors'] ?? 0.0, 4),
                ':sum_ms' => $this->decimal($record['sum_ms'], 2),
                ':max_ms' => $this->decimal($record['max_ms'], 2),
                ':histogram' => $record['histogram'],
                ':sample_text' => $record['sample_text'],
                ':last_ts' => $this->bindNullable($this->normalizeTs($record['last_ts'])),
            ];
            $stmt->execute(array_intersect_key($params, array_flip(array_map(static fn (string $c): string => ':' . $c, $columns))));
        }
    }

    private function hasClientErrors(): bool {
        if ($this->hasClientErrors === null) {
            try {
                // Not a probing SELECT: SQLite reads an unknown "quoted" identifier as a string literal.
                $statement = $this->pdo->prepare($this->dialect->columnsQuery(self::TABLE));
                $statement->execute($this->dialect->columnsQueryParams(self::TABLE));
                $this->hasClientErrors = in_array('client_errors', $statement->fetchAll(PDO::FETCH_COLUMN), true);
            } catch (Throwable) {
                $this->hasClientErrors = false;
            }
        }

        return $this->hasClientErrors;
    }

    /** Lowest `ts` across the raw tables, or null when they are all empty. */
    private function oldestRawTs(): ?string {
        $oldest = null;

        foreach ($this->rawTables as $table) {
            $value = $this->pdo->query(
                'SELECT MIN(' . $this->q('ts') . ') FROM ' . $this->q($table),
            )->fetchColumn();
            $ts = $this->normalizeTs($value);

            if ($ts !== null && ($oldest === null || $ts < $oldest)) {
                $oldest = $ts;
            }
        }

        return $oldest;
    }

    /** Unix timestamp (UTC) of the start of the hour of a `Y-m-d H:i:s`. */
    private function floorHour(string $ts): int {
        $date = new DateTimeImmutable($ts, new DateTimeZone('UTC'));

        return $date->setTime((int) $date->format('H'), 0)->getTimestamp();
    }

    /**
     * Normalizes a datetime coming from the driver (e.g. SQL Server `.000`) to
     * `Y-m-d H:i:s`; null/empty/invalid → null.
     */
    private function normalizeTs(mixed $value): ?string {
        if (!is_string($value) || $value === '') {
            return null;
        }

        try {
            return (new DateTimeImmutable($value, new DateTimeZone('UTC')))->format(self::FORMAT);
        } catch (Exception) {
            return null;
        }
    }

    /** Value bound to a datetime column (ISO form only on SQL Server, see SqlDate). */
    private function bind(string $ymdHis): string {
        return SqlDate::bind($ymdHis, $this->dialect);
    }

    private function bindNullable(?string $ymdHis): ?string {
        return $ymdHis === null ? null : $this->bind($ymdHis);
    }

    private function decimal(mixed $value, int $scale): string {
        $number = (float) $value;

        return number_format(is_finite($number) ? $number : 0.0, $scale, '.', '');
    }

    private function q(string $identifier): string {
        return $this->dialect->quoteIdentifier($identifier);
    }
}
