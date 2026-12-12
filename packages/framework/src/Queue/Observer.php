<?php

declare(strict_types=1);

namespace Mammu\Queue;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use InvalidArgumentException;
use PDO;

/**
 * Read-only operational view of the MySQL queue for dashboards and alerts.
 *
 * It never returns payloads. Every timestamp is UTC (`Y-m-d H:i:s`). Durations come from the attempt ledger
 * (`mammu_queue_attempts`), so they are exact rather than sampled.
 */
final class Observer {
    private const STATES = ['pending', 'reserved', 'completed', 'failed', 'cancelled'];
    private const MAX_LIMIT = 200;
    /** A worker that has not touched its heartbeat for this long is considered gone. */
    private const WORKER_STALE_SECONDS = 10;

    public function __construct(
        private readonly PDO $pdo,
    ) {
    }

    /**
     * One entry per queue that has jobs or workers: backlog, worker liveness and the last hour of throughput.
     *
     * `readyBacklog` counts pending jobs that are already due (availableAt <= now); jobs waiting for a retry
     * backoff or a delay are in `pending` but not in `readyBacklog`. `oldestReadyWaitSeconds` is the wait of the
     * oldest due job, so it is zero for a queue that is merely backing off.
     *
     * @return list<array<string, mixed>>
     */
    public function queues(): array {
        $states = $this->fetchAll('SELECT queue, state, COUNT(*) AS total FROM mammu_queue_jobs GROUP BY queue, state');
        $ready = $this->fetchAll(
            "SELECT queue, COUNT(*) AS total,
                MAX(GREATEST(0, TIMESTAMPDIFF(SECOND, available_at, UTC_TIMESTAMP(6)))) AS oldest
            FROM mammu_queue_jobs WHERE state = 'pending' AND available_at <= UTC_TIMESTAMP(6) GROUP BY queue",
        );
        $expired = $this->fetchAll(
            "SELECT queue, COUNT(*) AS total FROM mammu_queue_jobs
            WHERE state = 'reserved' AND lease_until <= UTC_TIMESTAMP(6) GROUP BY queue",
        );
        $workers = $this->fetchAll(
            'SELECT queue, COUNT(*) AS total, MAX(heartbeat_at) AS lastHeartbeat FROM mammu_queue_workers
            WHERE stopped_at IS NULL AND heartbeat_at >= UTC_TIMESTAMP(6) - INTERVAL ' . self::WORKER_STALE_SECONDS
            . ' SECOND GROUP BY queue',
        );
        $recent = $this->fetchAll(
            "SELECT j.queue AS queue,
                SUM(a.outcome = 'success') AS succeeded,
                SUM(a.outcome = 'failure') AS failed,
                SUM(a.outcome = 'abandoned') AS abandoned,
                AVG(a.wait_ms) AS avgWaitMs,
                AVG(a.duration_ms) AS avgDurationMs,
                MAX(a.finished_at) AS lastFinishedAt
            FROM mammu_queue_attempts a JOIN mammu_queue_jobs j ON j.id = a.job_id
            WHERE a.started_at >= UTC_TIMESTAMP(6) - INTERVAL 1 HOUR GROUP BY j.queue",
        );
        $lastRun = $this->fetchAll(
            "SELECT j.queue AS queue, MAX(a.finished_at) AS lastFinishedAt
            FROM mammu_queue_attempts a JOIN mammu_queue_jobs j ON j.id = a.job_id
            WHERE a.outcome = 'success' AND a.finished_at >= UTC_TIMESTAMP(6) - INTERVAL 24 HOUR GROUP BY j.queue",
        );

        $queues = [];

        foreach ($states as $row) {
            $queues[$row['queue']]['states'][$row['state']] = (int) $row['total'];
        }

        foreach ($workers as $row) {
            $queues[$row['queue']]['workers'] = ['active' => (int) $row['total'], 'lastHeartbeat' => $row['lastHeartbeat']];
        }

        $ready = array_column($ready, null, 'queue');
        $expired = array_column($expired, null, 'queue');
        $recent = array_column($recent, null, 'queue');
        $lastRun = array_column($lastRun, null, 'queue');

        $out = [];

        foreach ($queues as $name => $data) {
            $states = $data['states'] ?? [];
            $recentRow = $recent[$name] ?? [];
            $activeWorkers = (int) ($data['workers']['active'] ?? 0);
            $readyBacklog = (int) ($ready[$name]['total'] ?? 0);
            $oldestReady = isset($ready[$name]['oldest']) ? (int) $ready[$name]['oldest'] : 0;

            $out[] = [
                'queue' => (string) $name,
                'states' => $states + array_fill_keys(self::STATES, 0),
                'readyBacklog' => $readyBacklog,
                'oldestReadyWaitSeconds' => $oldestReady,
                'expiredReservations' => (int) ($expired[$name]['total'] ?? 0),
                'activeWorkers' => $activeWorkers,
                'lastHeartbeat' => $data['workers']['lastHeartbeat'] ?? null,
                'lastSuccessAt' => $lastRun[$name]['lastFinishedAt'] ?? null,
                'lastHour' => [
                    'succeeded' => (int) ($recentRow['succeeded'] ?? 0),
                    'failed' => (int) ($recentRow['failed'] ?? 0),
                    'abandoned' => (int) ($recentRow['abandoned'] ?? 0),
                    'avgWaitMs' => isset($recentRow['avgWaitMs']) ? round((float) $recentRow['avgWaitMs'], 1) : null,
                    'avgDurationMs' => isset($recentRow['avgDurationMs'])
                        ? round((float) $recentRow['avgDurationMs'], 1)
                        : null,
                ],
                // A queue with due work and nobody alive to run it is the "why did it stop" case.
                'health' => $this->health(
                    $activeWorkers,
                    $readyBacklog,
                    $oldestReady,
                    (int) ($recentRow['failed'] ?? 0) + (int) ($recentRow['abandoned'] ?? 0),
                ),
            ];
        }

        usort($out, static fn (array $a, array $b): int => $a['queue'] <=> $b['queue']);

        return $out;
    }

    /**
     * Newest jobs first. Filters are optional and exact; `stuck` keeps reserved jobs whose lease already expired
     * and pending jobs that are due but still waiting after `$stuckAfterSeconds`. `$names` restricts to a set of
     * exact job names (an empty list matches nothing) and `$correlationId` to one causal chain.
     *
     * @param list<string>|null $names
     * @return list<array<string, mixed>>
     */
    public function jobs(
        ?string $state = null,
        ?string $queue = null,
        ?string $name = null,
        int $limit = 50,
        bool $stuck = false,
        int $stuckAfterSeconds = 120,
        ?array $names = null,
        ?string $correlationId = null,
    ): array {
        if ($state !== null && !in_array($state, self::STATES, true)) {
            throw new InvalidArgumentException('Invalid job state.');
        }

        $where = ['1 = 1'];
        $binds = [];

        if ($state !== null) {
            $where[] = 'j.state = ?';
            $binds[] = $state;
        }

        if ($queue !== null && $queue !== '') {
            $where[] = 'j.queue = ?';
            $binds[] = $queue;
        }

        if ($name !== null && $name !== '') {
            $where[] = 'j.name = ?';
            $binds[] = $name;
        }

        if ($names !== null) {
            $where[] = $names === [] ? '0 = 1' : 'j.name IN (' . implode(',', array_fill(0, count($names), '?')) . ')';
            array_push($binds, ...$names);
        }

        if ($correlationId !== null && $correlationId !== '') {
            $where[] = 'j.correlation_id = ?';
            $binds[] = $correlationId;
        }

        if ($stuck) {
            $where[] = "((j.state = 'reserved' AND j.lease_until <= UTC_TIMESTAMP(6))
                OR (j.state = 'pending' AND j.available_at <= UTC_TIMESTAMP(6) - INTERVAL ? SECOND))";
            $binds[] = max(1, $stuckAfterSeconds);
        }

        $rows = $this->fetchAll(
            'SELECT j.id, j.name, j.version, j.queue, j.priority, j.state, j.attempt, j.max_attempts AS maxAttempts,
                j.timeout_seconds AS timeoutSeconds, j.available_at AS availableAt, j.created_at AS createdAt,
                j.finished_at AS finishedAt, j.lease_until AS leaseUntil, j.cancel_requested AS cancelRequested,
                j.origin_request_id AS originRequestId, j.correlation_id AS correlationId,
                (SELECT a.execution_id FROM mammu_queue_attempts a WHERE a.job_id = j.id
                    ORDER BY a.attempt DESC LIMIT 1) AS lastExecutionId,
                (SELECT a.outcome FROM mammu_queue_attempts a WHERE a.job_id = j.id
                    ORDER BY a.attempt DESC LIMIT 1) AS lastOutcome,
                (SELECT a.reason FROM mammu_queue_attempts a WHERE a.job_id = j.id
                    ORDER BY a.attempt DESC LIMIT 1) AS lastReason,
                (SELECT a.duration_ms FROM mammu_queue_attempts a WHERE a.job_id = j.id
                    ORDER BY a.attempt DESC LIMIT 1) AS lastDurationMs
            FROM mammu_queue_jobs j WHERE ' . implode(' AND ', $where)
            . ' ORDER BY j.created_at DESC, j.id DESC LIMIT ' . $this->limit($limit),
            $binds,
        );

        foreach ($rows as &$row) {
            $row['attempt'] = (int) $row['attempt'];
            $row['maxAttempts'] = (int) $row['maxAttempts'];
            $row['cancelRequested'] = (bool) $row['cancelRequested'];
            $row['lastDurationMs'] = $row['lastDurationMs'] === null ? null : (int) $row['lastDurationMs'];
        }

        unset($row);

        return $rows;
    }

    /**
     * Per job name over the window: runs, outcomes, wait and run time with exact percentiles.
     *
     * @param list<string>|null $names restrict to these exact job names
     * @return list<array<string, mixed>>
     */
    public function stats(DateTimeInterface $from, DateTimeInterface $to, int $limit = 50, ?array $names = null): array {
        $binds = [$this->utc($from), $this->utc($to)];
        $filter = '';

        if ($names !== null) {
            if ($names === []) {
                return [];
            }

            $filter = ' AND j.name IN (' . implode(',', array_fill(0, count($names), '?')) . ')';
            array_push($binds, ...$names);
        }

        $rows = $this->fetchAll(
            "WITH finished AS (
                SELECT j.name AS name, j.queue AS queue, a.outcome AS outcome, a.duration_ms AS duration_ms,
                    a.wait_ms AS wait_ms,
                    ROW_NUMBER() OVER (PARTITION BY j.name ORDER BY a.duration_ms) AS rn,
                    COUNT(*) OVER (PARTITION BY j.name) AS n
                FROM mammu_queue_attempts a JOIN mammu_queue_jobs j ON j.id = a.job_id
                WHERE a.finished_at >= ? AND a.finished_at < ? AND a.outcome <> 'running'{$filter}
            )
            SELECT name, MAX(queue) AS queue, MAX(n) AS runs,
                SUM(outcome = 'success') AS succeeded, SUM(outcome = 'failure') AS failed,
                SUM(outcome = 'abandoned') AS abandoned, SUM(outcome = 'cancelled') AS cancelled,
                AVG(duration_ms) AS avgDurationMs, MAX(duration_ms) AS maxDurationMs, AVG(wait_ms) AS avgWaitMs,
                MAX(wait_ms) AS maxWaitMs,
                MIN(CASE WHEN rn >= CEILING(n * 0.50) THEN duration_ms END) AS p50Ms,
                MIN(CASE WHEN rn >= CEILING(n * 0.95) THEN duration_ms END) AS p95Ms
            FROM finished GROUP BY name ORDER BY SUM(duration_ms) DESC LIMIT " . $this->limit($limit),
            $binds,
        );

        $out = [];

        foreach ($rows as $row) {
            $runs = (int) $row['runs'];
            $failed = (int) $row['failed'] + (int) $row['abandoned'];
            $out[] = [
                'name' => $row['name'],
                'queue' => $row['queue'],
                'runs' => $runs,
                'succeeded' => (int) $row['succeeded'],
                'failed' => (int) $row['failed'],
                'abandoned' => (int) $row['abandoned'],
                'cancelled' => (int) $row['cancelled'],
                'errorRate' => $runs > 0 ? round($failed / $runs, 4) : 0.0,
                'avgDurationMs' => round((float) $row['avgDurationMs'], 1),
                'p50Ms' => $row['p50Ms'] === null ? null : (int) $row['p50Ms'],
                'p95Ms' => $row['p95Ms'] === null ? null : (int) $row['p95Ms'],
                'maxDurationMs' => (int) $row['maxDurationMs'],
                'avgWaitMs' => round((float) $row['avgWaitMs'], 1),
                'maxWaitMs' => (int) $row['maxWaitMs'],
            ];
        }

        return $out;
    }

    /**
     * Hourly throughput of finished attempts, oldest first (hours without activity are absent).
     *
     * @return list<array{hour: string, succeeded: int, failed: int, abandoned: int, avgDurationMs: float}>
     */
    public function throughput(DateTimeInterface $from, DateTimeInterface $to, ?string $queue = null): array {
        $binds = [$this->utc($from), $this->utc($to)];
        $filter = '';

        if ($queue !== null && $queue !== '') {
            $filter = ' AND j.queue = ?';
            $binds[] = $queue;
        }

        $rows = $this->fetchAll(
            "SELECT DATE_FORMAT(a.finished_at, '%Y-%m-%d %H:00:00') AS hour,
                SUM(a.outcome = 'success') AS succeeded, SUM(a.outcome = 'failure') AS failed,
                SUM(a.outcome = 'abandoned') AS abandoned, AVG(a.duration_ms) AS avgDurationMs
            FROM mammu_queue_attempts a JOIN mammu_queue_jobs j ON j.id = a.job_id
            WHERE a.finished_at >= ? AND a.finished_at < ? AND a.outcome <> 'running'{$filter}
            GROUP BY hour ORDER BY hour",
            $binds,
        );

        return array_map(static fn (array $row): array => [
            'hour' => $row['hour'],
            'succeeded' => (int) $row['succeeded'],
            'failed' => (int) $row['failed'],
            'abandoned' => (int) $row['abandoned'],
            'avgDurationMs' => round((float) $row['avgDurationMs'], 1),
        ], $rows);
    }

    /**
     * Workers seen recently, alive first.
     *
     * @return list<array<string, mixed>>
     */
    public function workers(int $limit = 50): array {
        $rows = $this->fetchAll(
            'SELECT id, queue, pid, started_at AS startedAt, heartbeat_at AS heartbeatAt, stopped_at AS stoppedAt,
                processed, TIMESTAMPDIFF(SECOND, heartbeat_at, UTC_TIMESTAMP(6)) AS heartbeatAgeSeconds
            FROM mammu_queue_workers WHERE heartbeat_at >= UTC_TIMESTAMP(6) - INTERVAL 1 DAY
            ORDER BY (stopped_at IS NULL) DESC, heartbeat_at DESC LIMIT ' . $this->limit($limit),
        );

        return array_map(static function (array $row): array {
            $age = max(0, (int) $row['heartbeatAgeSeconds']);
            unset($row['heartbeatAgeSeconds']);
            $row['processed'] = (int) $row['processed'];
            $row['pid'] = (int) $row['pid'];
            $row['heartbeatAgeSeconds'] = $age;
            $row['alive'] = $row['stoppedAt'] === null && $age <= self::WORKER_STALE_SECONDS;

            return $row;
        }, $rows);
    }

    /**
     * One job with all its attempts; `null` when it does not exist or was pruned.
     *
     * @return array<string, mixed>|null
     */
    public function job(string $id): ?array {
        if (preg_match('/\A[a-f0-9]{32}\z/', $id) !== 1) {
            return null;
        }

        $job = $this->fetchAll(
            'SELECT id, name, version, queue, priority, state, attempt, max_attempts AS maxAttempts,
                timeout_seconds AS timeoutSeconds, available_at AS availableAt, created_at AS createdAt,
                finished_at AS finishedAt, lease_until AS leaseUntil, worker_id AS workerId,
                correlation_id AS correlationId, origin_request_id AS originRequestId
            FROM mammu_queue_jobs WHERE id = ?',
            [$id],
        )[0] ?? null;

        if ($job === null) {
            return null;
        }

        $job['attempts'] = $this->fetchAll(
            'SELECT execution_id AS executionId, attempt, worker_id AS workerId, started_at AS startedAt,
                finished_at AS finishedAt, wait_ms AS waitMs, duration_ms AS durationMs, outcome, reason
            FROM mammu_queue_attempts WHERE job_id = ? ORDER BY attempt',
            [$id],
        );

        return $job;
    }

    private function health(int $workers, int $readyBacklog, int $oldestReady, int $recentFailures): string {
        // Thirty seconds of grace: a job enqueued a moment ago has not had time to be picked up yet.
        if ($readyBacklog > 0 && $workers === 0 && $oldestReady >= 30) {
            return 'stalled';
        }

        if ($oldestReady >= 300) {
            return 'degraded';
        }

        return $recentFailures > 0 ? 'attention' : 'ok';
    }

    private function limit(int $limit): int {
        return max(1, min($limit, self::MAX_LIMIT));
    }

    private function utc(DateTimeInterface $date): string {
        return DateTimeImmutable::createFromInterface($date)->setTimezone(new DateTimeZone('UTC'))
            ->format('Y-m-d H:i:s');
    }

    /**
     * @param list<mixed> $binds
     * @return list<array<string, mixed>>
     */
    private function fetchAll(string $sql, array $binds = []): array {
        $statement = $this->pdo->prepare($sql);
        $statement->execute($binds);

        return $statement->fetchAll(PDO::FETCH_ASSOC);
    }
}
