<?php

declare(strict_types=1);

namespace Mammu\Scheduler;

use DateTimeImmutable;
use DateTimeZone;
use PDO;

/**
 * Read-only operational view of the scheduler: is the `scheduler:work` process alive, did each task run, how long
 * did it take and what is late. It never returns task definitions, payloads or reports.
 *
 * Timestamps are UTC (`Y-m-d H:i:s`). Run time comes from the queue attempt ledger of the job each occurrence
 * published, so the queue schema must live in the same database as the scheduler.
 */
final class Observer {
    private const MAX_LIMIT = 200;
    /**
     * The occurrence row is only reconciled on a scheduler tick, so while it still says queued/pending/reserved the
     * published job is the fresher source of truth. Needs `LEFT JOIN mammu_queue_jobs j ON j.id = o.job_id`.
     */
    private const EFFECTIVE_STATE = "IF(o.state IN ('queued', 'pending', 'reserved') AND j.state IS NOT NULL,
        j.state, o.state)";
    /** The scheduler heartbeat is refreshed continuously; this much silence means the process is gone. */
    private const SCOPE_STALE_SECONDS = 30;

    public function __construct(
        private readonly PDO $pdo,
        private readonly string $scope,
    ) {
    }

    /**
     * Liveness of the single `scheduler:work` process for this scope.
     *
     * @return array{scope: string, alive: bool, cursorAt: ?string, heartbeatAt: ?string, heartbeatAgeSeconds: ?int,
     *     cursorLagSeconds: ?int, occurrences: array<string, int>}
     */
    public function scheduler(): array {
        $row = $this->fetchAll(
            'SELECT cursor_at AS cursorAt, heartbeat_at AS heartbeatAt,
                TIMESTAMPDIFF(SECOND, heartbeat_at, UTC_TIMESTAMP(6)) AS heartbeatAge,
                TIMESTAMPDIFF(SECOND, cursor_at, UTC_TIMESTAMP(6)) AS cursorLag
            FROM mammu_scheduler_scopes WHERE scope = ?',
            [$this->scope],
        )[0] ?? null;

        $states = $this->fetchAll(
            'SELECT state, COUNT(*) AS total FROM mammu_scheduler_occurrences
            WHERE scope = ? AND scheduled_at >= UTC_TIMESTAMP() - INTERVAL 24 HOUR GROUP BY state',
            [$this->scope],
        );
        $age = $row === null || $row['heartbeatAge'] === null ? null : max(0, (int) $row['heartbeatAge']);

        return [
            'scope' => $this->scope,
            'alive' => $age !== null && $age <= self::SCOPE_STALE_SECONDS,
            'cursorAt' => $row['cursorAt'] ?? null,
            'heartbeatAt' => $row['heartbeatAt'] ?? null,
            'heartbeatAgeSeconds' => $age,
            'cursorLagSeconds' => $row === null || $row['cursorLag'] === null ? null : max(0, (int) $row['cursorLag']),
            'occurrences' => array_map('intval', array_column($states, 'total', 'state')),
        ];
    }

    /**
     * One row per registered task: what happens next and what happened last.
     *
     * `$described` is `Scheduler::describe()`. A task whose last published run is older than twice its own
     * cadence is flagged `late`; a task that never ran reports `lastScheduledAt = null`.
     *
     * @param list<array<string, mixed>> $described
     * @return list<array<string, mixed>>
     */
    public function tasks(array $described): array {
        $last = $this->fetchAll(
            'SELECT o.task_id AS taskId, o.scheduled_at AS scheduledAt, ' . self::EFFECTIVE_STATE . ' AS state,
                o.job_id AS jobId
            FROM mammu_scheduler_occurrences o
            LEFT JOIN mammu_queue_jobs j ON j.id = o.job_id
            JOIN (SELECT task_id, MAX(scheduled_at) AS at FROM mammu_scheduler_occurrences
                WHERE scope = ? AND state <> \'waiting\' GROUP BY task_id) m
              ON m.task_id = o.task_id AND m.at = o.scheduled_at
            WHERE o.scope = ?',
            [$this->scope, $this->scope],
        );
        $last = array_column($last, null, 'taskId');

        $window = $this->fetchAll(
            'SELECT o.task_id AS taskId, COUNT(DISTINCT o.id) AS runs,
                COUNT(DISTINCT CASE WHEN ' . self::EFFECTIVE_STATE . " = 'completed' THEN o.id END) AS completed,
                COUNT(DISTINCT CASE WHEN " . self::EFFECTIVE_STATE . " = 'failed' THEN o.id END) AS failed,
                COUNT(DISTINCT CASE WHEN " . self::EFFECTIVE_STATE . " = 'missing' THEN o.id END) AS missing,
                COUNT(DISTINCT CASE WHEN " . self::EFFECTIVE_STATE . " = 'cancelled' THEN o.id END) AS cancelled,
                AVG(a.duration_ms) AS avgDurationMs, MAX(a.duration_ms) AS maxDurationMs,
                MAX(CASE WHEN a.outcome = 'success' THEN a.finished_at END) AS lastSuccessAt
            FROM mammu_scheduler_occurrences o
            LEFT JOIN mammu_queue_jobs j ON j.id = o.job_id
            LEFT JOIN mammu_queue_attempts a ON a.job_id = o.job_id AND a.outcome <> 'running'
            WHERE o.scope = ? AND o.state <> 'waiting' AND o.scheduled_at >= UTC_TIMESTAMP() - INTERVAL 24 HOUR
            GROUP BY o.task_id",
            [$this->scope],
        );
        $window = array_column($window, null, 'taskId');

        $lastRun = $this->fetchAll(
            'SELECT o.task_id AS taskId, a.finished_at AS finishedAt, a.duration_ms AS durationMs, a.outcome,
                a.reason, a.execution_id AS executionId
            FROM mammu_scheduler_occurrences o
            JOIN mammu_queue_attempts a ON a.job_id = o.job_id
            JOIN (SELECT o2.task_id, MAX(a2.finished_at) AS at FROM mammu_scheduler_occurrences o2
                JOIN mammu_queue_attempts a2 ON a2.job_id = o2.job_id
                WHERE o2.scope = ? AND a2.outcome <> \'running\' GROUP BY o2.task_id) m
              ON m.task_id = o.task_id AND m.at = a.finished_at
            WHERE o.scope = ?',
            [$this->scope, $this->scope],
        );
        $lastRun = array_column($lastRun, null, 'taskId');

        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $out = [];

        foreach ($described as $task) {
            $id = (string) $task['id'];
            $stats = $window[$id] ?? [];
            $run = $lastRun[$id] ?? null;
            $scheduledAt = $last[$id]['scheduledAt'] ?? null;

            $out[] = [
                'id' => $id,
                'job' => $task['job'],
                'category' => $task['category'],
                'active' => (bool) $task['active'],
                'missedPolicy' => $task['missed'],
                'calendar' => $task['calendar'],
                'nextAt' => $task['nextAt'],
                'lastScheduledAt' => $scheduledAt,
                'lastState' => $last[$id]['state'] ?? null,
                'lastFinishedAt' => $run['finishedAt'] ?? null,
                'lastDurationMs' => isset($run['durationMs']) ? (int) $run['durationMs'] : null,
                'lastOutcome' => $run['outcome'] ?? null,
                'lastReason' => $run['reason'] ?? null,
                'lastExecutionId' => $run['executionId'] ?? null,
                'lastSuccessAt' => $stats['lastSuccessAt'] ?? null,
                'last24h' => [
                    'runs' => (int) ($stats['runs'] ?? 0),
                    'completed' => (int) ($stats['completed'] ?? 0),
                    'failed' => (int) ($stats['failed'] ?? 0),
                    'missing' => (int) ($stats['missing'] ?? 0),
                    'cancelled' => (int) ($stats['cancelled'] ?? 0),
                    'avgDurationMs' => isset($stats['avgDurationMs']) ? round((float) $stats['avgDurationMs'], 1) : null,
                    'maxDurationMs' => isset($stats['maxDurationMs']) ? (int) $stats['maxDurationMs'] : null,
                ],
                'late' => $task['active'] && $this->isLate($task, $scheduledAt, $now),
            ];
        }

        usort($out, static fn (array $a, array $b): int => $a['id'] <=> $b['id']);

        return $out;
    }

    /**
     * Newest occurrences first, with the run time of the job each one published.
     *
     * @return list<array<string, mixed>>
     */
    public function occurrences(?string $taskId = null, ?string $state = null, int $limit = 50): array {
        $where = ['o.scope = ?', "o.state <> 'waiting'"];
        $binds = [$this->scope];

        if ($taskId !== null && $taskId !== '') {
            $where[] = 'o.task_id = ?';
            $binds[] = $taskId;
        }

        if ($state !== null && $state !== '') {
            $where[] = self::EFFECTIVE_STATE . ' = ?';
            $binds[] = $state;
        }

        $rows = $this->fetchAll(
            'SELECT o.id, o.task_id AS taskId, o.scheduled_at AS scheduledAt, ' . self::EFFECTIVE_STATE . ' AS state,
                o.trigger_kind AS triggerKind, o.job_id AS jobId, o.updated_at AS updatedAt,
                (SELECT a.duration_ms FROM mammu_queue_attempts a WHERE a.job_id = o.job_id
                    ORDER BY a.attempt DESC LIMIT 1) AS durationMs,
                (SELECT a.wait_ms FROM mammu_queue_attempts a WHERE a.job_id = o.job_id
                    ORDER BY a.attempt DESC LIMIT 1) AS waitMs,
                (SELECT a.reason FROM mammu_queue_attempts a WHERE a.job_id = o.job_id
                    ORDER BY a.attempt DESC LIMIT 1) AS reason,
                (SELECT a.execution_id FROM mammu_queue_attempts a WHERE a.job_id = o.job_id
                    ORDER BY a.attempt DESC LIMIT 1) AS executionId
            FROM mammu_scheduler_occurrences o LEFT JOIN mammu_queue_jobs j ON j.id = o.job_id
            WHERE ' . implode(' AND ', $where)
            . ' ORDER BY o.scheduled_at DESC, o.id DESC LIMIT ' . max(1, min($limit, self::MAX_LIMIT)),
            $binds,
        );

        foreach ($rows as &$row) {
            $row['durationMs'] = $row['durationMs'] === null ? null : (int) $row['durationMs'];
            $row['waitMs'] = $row['waitMs'] === null ? null : (int) $row['waitMs'];
        }

        unset($row);

        return $rows;
    }

    /**
     * @param array<string, mixed> $task
     */
    private function isLate(array $task, ?string $lastScheduledAt, DateTimeImmutable $now): bool {
        $cadence = $this->cadenceSeconds($task, $now);

        if ($cadence === null) {
            return false;
        }

        if ($lastScheduledAt === null) {
            return false;
        }

        $last = new DateTimeImmutable($lastScheduledAt, new DateTimeZone('UTC'));

        return $now->getTimestamp() - $last->getTimestamp() > 2 * $cadence + 60;
    }

    /**
     * Seconds between two consecutive runs, derived from the next two fire times; `null` for one-shot tasks.
     *
     * @param array<string, mixed> $task
     */
    private function cadenceSeconds(array $task, DateTimeImmutable $now): ?int {
        $calendar = $task['calendar'] ?? [];

        if (($calendar['kind'] ?? null) === 'every' && is_int($calendar['seconds'] ?? null)) {
            return $calendar['seconds'];
        }

        if (($calendar['kind'] ?? null) !== 'cron' || !is_string($calendar['expression'] ?? null)) {
            return null;
        }

        $schedule = Schedule::cron($calendar['expression'], (string) ($calendar['timezone'] ?? 'UTC'));
        $first = $schedule->next($now);

        if ($first === null) {
            return null;
        }

        $second = $schedule->next($first);

        return $second === null ? null : $second->getTimestamp() - $first->getTimestamp();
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
