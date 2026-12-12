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
        $last = $this->lastOccurrences($described);
        $lastRun = $this->lastRuns($described);

        $window = $this->fetchAll(
            'SELECT t.task_id AS taskId, COUNT(*) AS runs,
                SUM(t.state = \'completed\') AS completed, SUM(t.state = \'failed\') AS failed,
                SUM(t.state = \'missing\') AS missing, SUM(t.state = \'cancelled\') AS cancelled,
                SUM(a.sumDuration) / NULLIF(SUM(a.attempts), 0) AS avgDurationMs, MAX(a.maxDuration) AS maxDurationMs,
                MAX(a.lastSuccessAt) AS lastSuccessAt
            FROM (SELECT o.task_id, o.job_id, ' . self::EFFECTIVE_STATE . ' AS state
                FROM mammu_scheduler_occurrences o LEFT JOIN mammu_queue_jobs j ON j.id = o.job_id
                WHERE o.scope = ? AND o.state <> \'waiting\' AND o.scheduled_at >= UTC_TIMESTAMP() - INTERVAL 24 HOUR) t
            LEFT JOIN LATERAL (SELECT COUNT(*) AS attempts, SUM(duration_ms) AS sumDuration,
                    MAX(duration_ms) AS maxDuration, MAX(CASE WHEN outcome = \'success\' THEN finished_at END) AS lastSuccessAt
                FROM mammu_queue_attempts WHERE job_id = t.job_id AND outcome <> \'running\') a ON TRUE
            GROUP BY t.task_id',
            [$this->scope],
        );
        $window = array_column($window, null, 'taskId');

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

        // Page first (index order, LIMIT), then look up the latest attempt of only those rows.
        $rows = $this->fetchAll(
            'SELECT t.id, t.taskId, t.scheduledAt, t.state, t.triggerKind, t.jobId, t.updatedAt,
                la.duration_ms AS durationMs, la.wait_ms AS waitMs, la.reason, la.execution_id AS executionId
            FROM (SELECT o.id, o.task_id AS taskId, o.scheduled_at AS scheduledAt, ' . self::EFFECTIVE_STATE . ' AS state,
                    o.trigger_kind AS triggerKind, o.job_id AS jobId, o.updated_at AS updatedAt
                FROM mammu_scheduler_occurrences o LEFT JOIN mammu_queue_jobs j ON j.id = o.job_id
                WHERE ' . implode(' AND ', $where)
            . ' ORDER BY o.scheduled_at DESC, o.id DESC LIMIT ' . max(1, min($limit, self::MAX_LIMIT)) . ') t
            LEFT JOIN LATERAL (SELECT a.duration_ms, a.wait_ms, a.reason, a.execution_id
                FROM mammu_queue_attempts a WHERE a.job_id = t.jobId ORDER BY a.attempt DESC LIMIT 1) la ON TRUE
            ORDER BY t.scheduledAt DESC, t.id DESC',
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
     * Latest published occurrence per task. The bulk query only reads the last 24 hours (index
     * `idx_scheduler_window`); the few tasks that did not run in that window (daily, weekly) are looked up one by
     * one through `idx_scheduler_task`, so the cost follows the number of tasks, not the history.
     *
     * @param list<array<string, mixed>> $described
     * @return array<string, array<string, mixed>>
     */
    private function lastOccurrences(array $described): array {
        $rows = $this->fetchAll(
            'SELECT taskId, scheduledAt, state, jobId FROM (
                SELECT o.task_id AS taskId, o.scheduled_at AS scheduledAt, ' . self::EFFECTIVE_STATE . ' AS state,
                    o.job_id AS jobId, ROW_NUMBER() OVER (PARTITION BY o.task_id ORDER BY o.scheduled_at DESC, o.id DESC) AS rn
                FROM mammu_scheduler_occurrences o LEFT JOIN mammu_queue_jobs j ON j.id = o.job_id
                WHERE o.scope = ? AND o.state <> \'waiting\' AND o.scheduled_at >= UTC_TIMESTAMP() - INTERVAL 24 HOUR) r
            WHERE rn = 1',
            [$this->scope],
        );
        $out = array_column($rows, null, 'taskId');

        foreach ($described as $task) {
            $id = (string) $task['id'];

            if (isset($out[$id])) {
                continue;
            }

            $row = $this->fetchAll(
                'SELECT o.task_id AS taskId, o.scheduled_at AS scheduledAt, ' . self::EFFECTIVE_STATE . ' AS state,
                    o.job_id AS jobId
                FROM mammu_scheduler_occurrences o LEFT JOIN mammu_queue_jobs j ON j.id = o.job_id
                WHERE o.scope = ? AND o.task_id = ? AND o.state <> \'waiting\'
                ORDER BY o.scheduled_at DESC, o.id DESC LIMIT 1',
                [$this->scope, $id],
            )[0] ?? null;

            if ($row !== null) {
                $out[$id] = $row;
            }
        }

        return $out;
    }

    /**
     * Latest finished attempt per task, with the same 24-hour bulk query plus per-task fallback as
     * `lastOccurrences()`.
     *
     * @param list<array<string, mixed>> $described
     * @return array<string, array<string, mixed>>
     */
    private function lastRuns(array $described): array {
        $rows = $this->fetchAll(
            'SELECT taskId, finishedAt, durationMs, outcome, reason, executionId FROM (
                SELECT o.task_id AS taskId, a.finished_at AS finishedAt, a.duration_ms AS durationMs, a.outcome,
                    a.reason, a.execution_id AS executionId,
                    ROW_NUMBER() OVER (PARTITION BY o.task_id ORDER BY a.finished_at DESC) AS rn
                FROM mammu_scheduler_occurrences o JOIN mammu_queue_attempts a ON a.job_id = o.job_id
                WHERE o.scope = ? AND o.scheduled_at >= UTC_TIMESTAMP() - INTERVAL 24 HOUR
                    AND a.outcome <> \'running\') r
            WHERE rn = 1',
            [$this->scope],
        );
        $out = array_column($rows, null, 'taskId');

        foreach ($described as $task) {
            $id = (string) $task['id'];

            if (isset($out[$id])) {
                continue;
            }

            $row = $this->fetchAll(
                'SELECT o.task_id AS taskId, a.finished_at AS finishedAt, a.duration_ms AS durationMs, a.outcome,
                    a.reason, a.execution_id AS executionId
                FROM mammu_scheduler_occurrences o JOIN mammu_queue_attempts a ON a.job_id = o.job_id
                WHERE o.scope = ? AND o.task_id = ? AND a.outcome <> \'running\'
                ORDER BY a.finished_at DESC LIMIT 1',
                [$this->scope, $id],
            )[0] ?? null;

            if ($row !== null) {
                $out[$id] = $row;
            }
        }

        return $out;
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
