<?php

declare(strict_types=1);

namespace Mammu\Monitor;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Exception;
use Mammu\Database\Dialect\DialectFactory;
use Mammu\Database\Dialect\DialectInterface;
use Mammu\Enum\DbDriver;
use Mammu\Support\ConfigKeys;
use PDO;
use Throwable;

/**
 * Read-only API over the monitor data.
 *
 * Aggregates come from `mammu_monitor_rollups` (fast, aggregate retention);
 * only `request()` reads the raw tables. Returns plain arrays with numbers
 * converted to float.
 *
 * Ranges: `from`/`to` are converted to UTC; a rollup row is included when
 * `bucket_hour >= hour(from)` and `bucket_hour < to` (the `from` hour is
 * rounded down, `to` is exclusive). `from >= to` returns `[]`.
 *
 * Database failures propagate as `PDOException`; a corrupt histogram never
 * throws (it becomes an empty histogram: it does not contribute to the range;
 * percentiles are 0.0 only when every hour in the range is corrupt).
 */
final class Reader {
    private const TABLE = 'mammu_monitor_rollups';
    private const FORMAT = 'Y-m-d H:i:s';

    private const MIN_LIMIT = 1;
    private const MAX_LIMIT = 1000;

    /** Keys per `IN (...)` batch (SQL Server accepts at most 2100 parameters). */
    private const CHUNK = 500;

    /**
     * Ordering whitelist of `routes()`: every option maps to a fixed SQL
     * expression — the received value is never interpolated. `avgMs` is computed
     * in SQL with a division-by-zero guard; `* 1.0` avoids integer division in
     * SQLite (decimal columns may be stored as INTEGER there).
     */
    private const ROUTE_ORDER = [
        'sumMs' => 'SUM({sum_ms})',
        'hits' => 'SUM({hits})',
        'errors' => 'SUM({errors})',
        'maxMs' => 'MAX({max_ms})',
        'avgMs' => 'CASE WHEN SUM({hits}) > 0 THEN SUM({sum_ms}) * 1.0 / SUM({hits}) ELSE 0 END',
    ];

    private ?PDO $resolvedPdo = null;
    private ?bool $hasClientErrors = null;
    private ?DialectInterface $resolvedDialect = null;

    /**
     * @param Config               $config   monitor configuration (database key)
     * @param array<string, mixed> $dbConfigs database configurations
     * @param PDO|null             $pdo      already open connection; without it, the
     *                                       dedicated connection is opened on first use
     * @param string|null          $database `db` key (default: `settings.monitor.database`)
     * @param DialectInterface|null $dialect explicit dialect (test seam)
     */
    public function __construct(
        private readonly Config $config,
        private readonly array $dbConfigs = [],
        private readonly ?PDO $pdo = null,
        private readonly ?string $database = null,
        private readonly ?DialectInterface $dialect = null,
    ) {
    }

    /**
     * Routes (`request` metric) sorted descending by `$orderBy`
     * (`sumMs|hits|errors|maxMs|avgMs`; any other value becomes `sumMs`; the
     * legacy alias `sum_ms` also works).
     *
     * @return list<array{key: string, method: string, route: string, hits: float, errors: float, errorRate: float, avgMs: float, maxMs: float, p50Ms: float, p95Ms: float, p99Ms: float}>
     */
    public function routes(
        DateTimeInterface $from,
        DateTimeInterface $to,
        int $limit = 20,
        string $orderBy = 'sumMs',
    ): array {
        $items = $this->ranking('request', $from, $to, $limit, $orderBy);

        foreach ($items as &$item) {
            // Key written by the Rollup: "METHOD route" (split at the first space).
            $parts = explode(' ', $item['key'], 2);
            [$method, $route] = count($parts) === 2 ? $parts : ['', $item['key']];
            $item = ['key' => $item['key'], 'method' => $method, 'route' => $route] + array_slice($item, 1);
        }

        unset($item);

        return $items;
    }

    /**
     * External calls (`external` metric) by `kind:target`, with the same rules
     * as `routes()` (range, limit, `$orderBy` from a fixed list, merged
     * percentiles). `kind`/`target` are split at the FIRST `:` of the key (the
     * target may contain `:`, e.g. an IPv6 host).
     *
     * @return list<array{key: string, kind: string, target: string, hits: float, errors: float, errorRate: float, avgMs: float, maxMs: float, p50Ms: float, p95Ms: float, p99Ms: float}>
     */
    public function external(
        DateTimeInterface $from,
        DateTimeInterface $to,
        int $limit = 20,
        string $orderBy = 'sumMs',
    ): array {
        $items = $this->ranking('external', $from, $to, $limit, $orderBy);

        foreach ($items as &$item) {
            $parts = explode(':', $item['key'], 2);
            [$kind, $target] = count($parts) === 2 ? $parts : ['', $item['key']];
            $item = ['key' => $item['key'], 'kind' => $kind, 'target' => $target] + array_slice($item, 1);
        }

        unset($item);

        return $items;
    }

    /**
     * CLI ranking, with the same UTC range, weights and percentiles as `routes()`.
     *
     * @return list<array{key: string, hits: float, errors: float, errorRate: float, avgMs: float, maxMs: float, p50Ms: float, p95Ms: float, p99Ms: float}>
     */
    public function jobs(
        DateTimeInterface $from,
        DateTimeInterface $to,
        int $limit = 20,
        string $orderBy = 'sumMs',
    ): array {
        return $this->ranking('job', $from, $to, $limit, $orderBy);
    }

    /**
     * @return list<array{key: string, hits: float, errors: float, errorRate: float, avgMs: float, maxMs: float, p50Ms: float, p95Ms: float, p99Ms: float}>
     */
    public function commands(
        DateTimeInterface $from,
        DateTimeInterface $to,
        int $limit = 20,
        string $orderBy = 'sumMs',
    ): array {
        return $this->ranking('command', $from, $to, $limit, $orderBy);
    }

    /**
     * Raw detail; the correlationId is not an association key.
     *
     * @return array{execution: array<string, mixed>, queries: list<array<string, mixed>>, exceptions: list<array<string, mixed>>, external: list<array<string, mixed>>}|null
     */
    public function execution(string $executionId): ?array {
        if (preg_match('/\A[a-f0-9]{32}\z/', $executionId) !== 1) {
            return null;
        }

        $rows = $this->rawRows('mammu_monitor_executions', $executionId, 'execution_id');

        if ($rows === []) {
            return null;
        }

        return [
            'execution' => $rows[0],
            'queries' => $this->rawRows('mammu_monitor_execution_queries', $executionId, 'execution_id'),
            'exceptions' => $this->rawRows('mammu_monitor_execution_exceptions', $executionId, 'execution_id'),
            'external' => $this->rawRows('mammu_monitor_execution_external', $executionId, 'execution_id'),
        ];
    }

    /**
     * Common core of `routes()` and `external()`: top-N of a metric with error
     * rate, average and percentiles from the merged histogram (top-N only).
     *
     * @return list<array{key: string, hits: float, errors: float, errorRate: float, avgMs: float, maxMs: float, p50Ms: float, p95Ms: float, p99Ms: float}>
     */
    private function ranking(
        string $metric,
        DateTimeInterface $from,
        DateTimeInterface $to,
        int $limit,
        string $orderBy,
    ): array {
        $range = $this->range($from, $to);

        if ($range === null) {
            return [];
        }

        // Accepts camelCase (`sumMs`) and the legacy alias (`sum_ms`); off the list becomes `sumMs`.
        $order = self::ROUTE_ORDER[ConfigKeys::camelKey($orderBy)] ?? self::ROUTE_ORDER['sumMs'];
        $rows = $this->aggregate($metric, $range, $this->limit($limit), $order);
        $histograms = $this->histograms($metric, $range, array_column($rows, 'k'));

        $out = [];

        foreach ($rows as $row) {
            $key = (string) $row['k'];
            $hits = (float) $row['hits'];
            $errors = (float) $row['errors'];
            $maxMs = (float) $row['max_ms'];
            $histogram = $histograms[$key] ?? Histogram::empty();

            $out[] = [
                'key' => $key,
                'hits' => $hits,
                'errors' => $errors,
                'errorRate' => $this->ratio($errors, $hits),
                'clientErrors' => (float) $row['client_errors'],
                'clientErrorRate' => $this->ratio((float) $row['client_errors'], $hits),
                'avgMs' => $this->ratio((float) $row['sum_ms'], $hits),
                'maxMs' => $maxMs,
                'p50Ms' => Histogram::percentile($histogram, 50, $maxMs),
                'p95Ms' => Histogram::percentile($histogram, 95, $maxMs),
                'p99Ms' => Histogram::percentile($histogram, 99, $maxMs),
            ];
        }

        return $out;
    }

    /**
     * Queries (`query` metric) by `sql_hash`, sorted by total time descending;
     * `sql` is the `sample_text` of the most recent hour of the hash.
     *
     * @return list<array{sqlHash: string, sql: ?string, hits: float, avgMs: float, maxMs: float, p95Ms: float}>
     */
    public function slowQueries(DateTimeInterface $from, DateTimeInterface $to, int $limit = 20): array {
        $range = $this->range($from, $to);

        if ($range === null) {
            return [];
        }

        $rows = $this->aggregate('query', $range, $this->limit($limit), self::ROUTE_ORDER['sumMs']);
        $keys = array_column($rows, 'k');
        $histograms = $this->histograms('query', $range, $keys);
        $texts = $this->latestTexts('query', $rows);

        $out = [];

        foreach ($rows as $row) {
            $key = (string) $row['k'];
            $hits = (float) $row['hits'];
            $maxMs = (float) $row['max_ms'];
            $out[] = [
                'sqlHash' => $key,
                'sql' => $texts[$key] ?? null,
                'hits' => $hits,
                'avgMs' => $this->ratio((float) $row['sum_ms'], $hits),
                'maxMs' => $maxMs,
                'p95Ms' => Histogram::percentile($histograms[$key] ?? Histogram::empty(), 95, $maxMs),
            ];
        }

        return $out;
    }

    /**
     * Exceptions (`exception` metric) by class, sorted by `hits` descending;
     * `lastTs` is the latest occurrence and `message` is the `sample_text` of the
     * most recent hour of the class.
     *
     * @return list<array{exceptionClass: string, hits: float, lastTs: ?string, message: ?string}>
     */
    public function exceptions(DateTimeInterface $from, DateTimeInterface $to, int $limit = 20): array {
        $range = $this->range($from, $to);

        if ($range === null) {
            return [];
        }

        $rows = $this->aggregate('exception', $range, $this->limit($limit), self::ROUTE_ORDER['hits']);
        $texts = $this->latestTexts('exception', $rows);

        $out = [];

        foreach ($rows as $row) {
            $key = (string) $row['k'];
            $out[] = [
                'exceptionClass' => $key,
                'hits' => (float) $row['hits'],
                'lastTs' => $this->normalizeTs($row['last_ts']),
                'message' => $texts[$key] ?? null,
            ];
        }

        return $out;
    }

    /**
     * Hourly series (ascending order) of the `request` metric. Hours without any
     * rollup row do not appear (the series is not filled with zeros).
     *
     * @return list<array{hour: ?string, hits: float, errors: float, clientErrors: float, avgMs: float}>
     */
    public function throughput(DateTimeInterface $from, DateTimeInterface $to): array {
        $range = $this->range($from, $to);

        if ($range === null) {
            return [];
        }

        $hour = $this->q('bucket_hour');
        $sql = "SELECT {$hour} AS bh, SUM({$this->q('hits')}) AS hits, SUM({$this->q('errors')}) AS errors,"
            . " {$this->clientErrorsSql()} AS client_errors, SUM({$this->q('sum_ms')}) AS sum_ms"
            . ' FROM ' . $this->q(self::TABLE)
            . " WHERE {$this->q('metric')} = ? AND {$hour} >= ? AND {$hour} < ?"
            . " GROUP BY {$hour} ORDER BY {$hour} ASC";

        $out = [];

        foreach ($this->fetchAll($sql, ['request', $range[0], $range[1]]) as $row) {
            $hits = (float) $row['hits'];
            $out[] = [
                'hour' => $this->normalizeTs($row['bh']),
                'hits' => $hits,
                'errors' => (float) $row['errors'],
                'clientErrors' => (float) $row['client_errors'],
                'avgMs' => $this->ratio((float) $row['sum_ms'], $hits),
            ];
        }

        return $out;
    }

    /**
     * `client_errors` was added after the first release. Until `monitor:install` applies its migration the column does
     * not exist, and reads degrade to zero instead of failing.
     */
    private function clientErrorsSql(): string {
        if ($this->hasClientErrors === null) {
            try {
                // Not a probing SELECT: SQLite reads an unknown "quoted" identifier as a string literal.
                $statement = $this->pdo()->prepare($this->dialect()->columnsQuery(self::TABLE));
                $statement->execute($this->dialect()->columnsQueryParams(self::TABLE));
                $this->hasClientErrors = in_array('client_errors', $statement->fetchAll(PDO::FETCH_COLUMN), true);
            } catch (Throwable) {
                $this->hasClientErrors = false;
            }
        }

        return $this->hasClientErrors ? 'SUM(' . $this->q('client_errors') . ')' : '0';
    }

    /**
     * Detail of a request from the **raw** tables: the request row, its queries,
     * exceptions and external calls (in `id` order). Rows come as the driver
     * returns them. `null` when the request does not exist (including after raw
     * retention).
     *
     * @return array{request: array<string, mixed>, queries: list<array<string, mixed>>, exceptions: list<array<string, mixed>>, external: list<array<string, mixed>>}|null
     */
    public function request(string $requestId): ?array {
        if ($requestId === '') {
            return null;
        }

        $requests = $this->rawRows('mammu_monitor_requests', $requestId);

        if ($requests === []) {
            return null;
        }

        return [
            'request' => $requests[0],
            'queries' => $this->rawRows('mammu_monitor_queries', $requestId),
            'exceptions' => $this->rawRows('mammu_monitor_exceptions', $requestId),
            'external' => $this->rawRows('mammu_monitor_external', $requestId),
        ];
    }

    /**
     * Top-N of a metric: sums, maxima and the most recent hour per key, already
     * sorted and limited in SQL.
     *
     * @param array{0: string, 1: string} $range
     * @return list<array<string, mixed>>
     */
    private function aggregate(string $metric, array $range, int $limit, string $orderTemplate): array {
        $order = strtr($orderTemplate, [
            '{sum_ms}' => $this->q('sum_ms'),
            '{hits}' => $this->q('hits'),
            '{errors}' => $this->q('errors'),
            '{max_ms}' => $this->q('max_ms'),
        ]);
        $key = $this->q('metric_key');
        $hour = $this->q('bucket_hour');

        $sql = 'SELECT ' . $this->dialect()->topClause($limit, null)
            . "{$key} AS k, SUM({$this->q('hits')}) AS hits, SUM({$this->q('errors')}) AS errors,"
            . " {$this->clientErrorsSql()} AS client_errors,"
            . " SUM({$this->q('sum_ms')}) AS sum_ms, MAX({$this->q('max_ms')}) AS max_ms,"
            . " MAX({$this->q('last_ts')}) AS last_ts, MAX({$hour}) AS latest"
            . ' FROM ' . $this->q(self::TABLE)
            . " WHERE {$this->q('metric')} = ? AND {$hour} >= ? AND {$hour} < ?"
            . " GROUP BY {$key}"
            . " ORDER BY {$order} DESC, {$key} ASC"
            . $this->dialect()->limitOffsetClause($limit, null);

        return $this->fetchAll($sql, [$metric, $range[0], $range[1]]);
    }

    /**
     * Merged histograms (sum of every hour in the range), read only for the
     * requested keys, in batches.
     *
     * @param array{0: string, 1: string} $range
     * @param list<mixed> $keys
     * @return array<string, list<float>> key => counts
     */
    private function histograms(string $metric, array $range, array $keys): array {
        $key = $this->q('metric_key');
        $hour = $this->q('bucket_hour');

        $merged = [];

        foreach (array_chunk(array_map('strval', $keys), self::CHUNK) as $chunk) {
            $marks = implode(', ', array_fill(0, count($chunk), '?'));
            $sql = "SELECT {$key} AS k, {$this->q('histogram')} AS hist FROM " . $this->q(self::TABLE)
                . " WHERE {$this->q('metric')} = ? AND {$hour} >= ? AND {$hour} < ? AND {$key} IN ({$marks})";

            foreach ($this->fetchAll($sql, array_merge([$metric, $range[0], $range[1]], $chunk)) as $row) {
                $rowKey = (string) $row['k'];
                $histogram = Histogram::decode(is_string($row['hist']) ? $row['hist'] : null);
                $merged[$rowKey] = Histogram::merge($merged[$rowKey] ?? Histogram::empty(), $histogram);
            }
        }

        return $merged;
    }

    /**
     * `sample_text` of the most recent hour of each key. No `MAX()` over text
     * (SQL Server does not accept it for `text`): the hour comes from the
     * aggregate (`latest`) and the text is read by exact (bucket_hour,
     * metric_key) pairs, in batches.
     *
     * @param list<array<string, mixed>> $rows aggregate() rows
     * @return array<string, string|null> key => text
     */
    private function latestTexts(string $metric, array $rows): array {
        $pairs = [];

        foreach ($rows as $row) {
            $latest = $this->normalizeTs($row['latest']);

            if ($latest !== null) {
                $pairs[] = [$latest, (string) $row['k']];
            }
        }

        $hour = $this->q('bucket_hour');
        $key = $this->q('metric_key');

        $texts = [];

        // 2 parameters per pair + 1 for the metric: batches of 300 stay well below 2100.
        foreach (array_chunk($pairs, 300) as $chunk) {
            $conditions = [];
            $params = [$metric];

            foreach ($chunk as [$bucket, $rowKey]) {
                $conditions[] = "({$hour} = ? AND {$key} = ?)";
                $params[] = SqlDate::bind($bucket, $this->dialect());
                $params[] = $rowKey;
            }

            $sql = "SELECT {$key} AS k, {$this->q('sample_text')} AS t FROM " . $this->q(self::TABLE)
                . " WHERE {$this->q('metric')} = ? AND (" . implode(' OR ', $conditions) . ')';

            foreach ($this->fetchAll($sql, $params) as $row) {
                $texts[(string) $row['k']] = $row['t'] === null ? null : (string) $row['t'];
            }
        }

        return $texts;
    }

    /**
     * Raw rows of a request, in `id` order.
     *
     * @return list<array<string, mixed>>
     */
    private function rawRows(string $table, string $requestId, string $idColumn = 'request_id'): array {
        $stmt = $this->pdo()->prepare(
            'SELECT * FROM ' . $this->q($table)
            . ' WHERE ' . $this->q($idColumn) . ' = ? ORDER BY ' . $this->q('id') . ' ASC',
        );
        $stmt->execute([$requestId]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $stmt->closeCursor();

        // snake_case columns in the database; camelCase in the output.
        return array_map(static fn (array $row): array => ConfigKeys::camelize($row), $rows);
    }

    /**
     * @param list<mixed> $params
     * @return list<array<string, mixed>> aliases lowercased (some drivers return them uppercase)
     */
    private function fetchAll(string $sql, array $params): array {
        $stmt = $this->pdo()->prepare($sql);
        $stmt->execute($params);

        $rows = [];

        while (($row = $stmt->fetch(PDO::FETCH_ASSOC)) !== false) {
            $rows[] = array_change_key_case($row, CASE_LOWER);
        }

        $stmt->closeCursor();

        return $rows;
    }

    /**
     * Converts the range to UTC: `from` rounded down to the start of the hour,
     * `to` exclusive (fractions of a second round up, so the hour starting
     * exactly at the truncated second is not lost).
     *
     * @return array{0: string, 1: string}|null null when `from >= to`
     */
    private function range(DateTimeInterface $from, DateTimeInterface $to): ?array {
        if ($from >= $to) {
            return null;
        }

        $utc = new DateTimeZone('UTC');
        $fromUtc = DateTimeImmutable::createFromInterface($from)->setTimezone($utc);
        $toUtc = DateTimeImmutable::createFromInterface($to)->setTimezone($utc);

        $fromUtc = $fromUtc->setTime((int) $fromUtc->format('H'), 0);

        if ((int) $toUtc->format('u') > 0) {
            $toUtc = $toUtc->setTime(
                (int) $toUtc->format('H'),
                (int) $toUtc->format('i'),
                (int) $toUtc->format('s'),
            )->modify('+1 second');
        }

        // Values bound to `bucket_hour` (ISO form only on SQL Server, see SqlDate).
        return [
            SqlDate::bind($fromUtc->format(self::FORMAT), $this->dialect()),
            SqlDate::bind($toUtc->format(self::FORMAT), $this->dialect()),
        ];
    }

    private function limit(int $limit): int {
        return max(self::MIN_LIMIT, min(self::MAX_LIMIT, $limit));
    }

    private function ratio(float $a, float $b): float {
        return $b > 0.0 ? $a / $b : 0.0;
    }

    /** Normalizes a driver datetime (e.g. SQL Server `.000`) to `Y-m-d H:i:s`. */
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

    /** Dedicated monitor connection, opened only on first use. */
    private function pdo(): PDO {
        if ($this->pdo !== null) {
            return $this->pdo;
        }

        return $this->resolvedPdo ??= Connection::open($this->config, $this->dbConfigs, $this->databaseName());
    }

    /**
     * Dialect of the configured database; without a config (standalone injected
     * PDO), inferred from the PDO driver.
     */
    private function dialect(): DialectInterface {
        if ($this->dialect !== null) {
            return $this->dialect;
        }

        if ($this->resolvedDialect !== null) {
            return $this->resolvedDialect;
        }

        $config = $this->dbConfigs[$this->databaseName()] ?? null;

        if (is_array($config)) {
            return $this->resolvedDialect = DialectFactory::fromConfig($config);
        }

        $driver = match ($this->pdo()->getAttribute(PDO::ATTR_DRIVER_NAME)) {
            'sqlite' => DbDriver::SQLite,
            'pgsql' => DbDriver::PostgreSQL,
            'sqlsrv', 'dblib' => DbDriver::SQLServer,
            default => DbDriver::MySQL,
        };

        return $this->resolvedDialect = DialectFactory::make($driver);
    }

    private function databaseName(): string {
        return $this->database ?? $this->config->database();
    }

    private function q(string $identifier): string {
        return $this->dialect()->quoteIdentifier($identifier);
    }
}
