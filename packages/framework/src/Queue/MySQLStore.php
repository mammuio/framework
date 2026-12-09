<?php

declare(strict_types=1);

namespace Mammu\Queue;

use Closure;
use InvalidArgumentException;
use LogicException;
use PDO;
use PDOException;
use PDOStatement;
use RuntimeException;
use Throwable;

/**
 * Operational persistence exclusively for MySQL 8.4+, without Connect instrumentation/transactions.
 */
final class MySQLStore implements Store, OutboxReceiptStore {
    /** @param array<string, mixed> $config
     * @param array<string, mixed> $dbConfigs */
    public function __construct(
        private readonly PDO $pdo,
        private readonly array $config = [],
        private readonly array $dbConfigs = [],
    ) {
        Connection::check($pdo);
        $statement = $pdo->query('SHOW TABLES');
        $tables = $statement !== false ? $statement->fetchAll(PDO::FETCH_COLUMN) : [];
        if (array_diff(Installer::TABLES, $tables) !== []) {
            throw new RuntimeException('Queue schema missing; run module:install queue.');
        }
        if ($pdo->inTransaction()) {
            throw new LogicException('Store requires an operational connection without an active external transaction.');
        }
    }

    public function enqueue(JobContext $context, array $payload, array $config, int $delay, ?string $dedup): EnqueuedJob {
        if ($this->pdo->inTransaction()) {
            throw new LogicException('Enqueue requires its own operational commit; use outbox for domain atomicity.');
        }

        return $this->insert($context, $payload, $config, $delay, $dedup);
    }

    /**
     * Receipt without FK: job pruning must not reopen the origin publish/ack window.
     */
    public function publishOutbox(array $envelope): EnqueuedJob {
        $context = new JobContext(
            $envelope['name'],
            $envelope['version'],
            $envelope['queue'],
            $envelope['priority'],
            $envelope['correlationId'],
            $envelope['parentExecutionId'],
            $envelope['originRequestId'],
            $envelope['id'],
        );
        $fingerprint = hash('sha256', json_encode($envelope, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION));
        $binding = $this->outboxBinding();
        if ($binding !== null && $binding['location'] !== $this->outboxLocation()) {
            throw new LogicException('Divergent MySQL location; restore quarantined.');
        }

        /** @var EnqueuedJob */
        return OutboxControl::publish($binding, $envelope, fn (): EnqueuedJob => $this->transaction(
            function () use ($binding, $envelope, $context, $fingerprint): EnqueuedJob {
                if ($this->outboxBinding(true) != $binding) {
                    throw new LogicException('Binding changed during publication; reconcile before retrying.');
                }
                try {
                    $this->query(
                        'INSERT INTO mammu_queue_outbox_receipts (id,fingerprint,correlation_id,source_id,generation,created_at) VALUES (?,?,?,?,?,UTC_TIMESTAMP(6))',
                        [
                            $context->jobId,
                            $fingerprint,
                            $context->correlationId,
                            $envelope['outboxIdentity']['sourceId'] ?? null,
                            $envelope['outboxIdentity']['generation'] ?? null,
                        ],
                    );
                } catch (PDOException $e) {
                    if ($e->getCode() !== '23000') {
                        throw $e;
                    }
                    $receipt = $this->query(
                        'SELECT fingerprint,correlation_id FROM mammu_queue_outbox_receipts WHERE id=? FOR UPDATE',
                        [$context->jobId],
                    )->fetch(PDO::FETCH_ASSOC);
                    if (!is_array($receipt)) {
                        throw $e;
                    }
                    if (!hash_equals((string) $receipt['fingerprint'], $fingerprint)) {
                        throw new LogicException('Outbox identity reused with different content.');
                    }

                    return new EnqueuedJob($context->jobId, (string) $receipt['correlation_id'], true);
                }

                return $this->insert($context, $envelope['payload'], $envelope, $envelope['delaySeconds'], null);
            },
        ), $this->config, $this->dbConfigs);
    }

    public function outboxLocation(): string {
        $row = $this->query('SELECT @@server_uuid,DATABASE()')->fetch(PDO::FETCH_NUM);

        return 'mysql:' . hash('sha256', json_encode($row, JSON_THROW_ON_ERROR));
    }

    /**
     * @return array<string, mixed>|null
     */
    public function outboxBinding(bool $lock = false): ?array {
        $raw = $this->query(
            'SELECT binding FROM mammu_queue_outbox_binding WHERE singleton=1' . ($lock ? ' FOR SHARE' : ''),
        )->fetchColumn();
        if ($raw === false) {
            throw new RuntimeException('Binding marker missing; run module:install queue.');
        }
        if ($raw === null) {
            return null;
        }

        /** @var array<string, mixed> $decoded */
        $decoded = json_decode((string) $raw, true, 64, JSON_THROW_ON_ERROR);

        return $decoded;
    }

    public function bindOutbox(array $binding): void {
        $control = OutboxControl::configured($this->config, $this->dbConfigs);
        $control->validateTarget($this->pdo);
        $control->assertBinding($binding);
        if (($binding['location'] ?? null) !== $this->outboxLocation()) {
            throw new LogicException('Divergent target location.');
        }

        $this->transaction(function () use ($binding): void {
            $raw = $this->query('SELECT binding FROM mammu_queue_outbox_binding WHERE singleton=1 FOR UPDATE')->fetchColumn();
            if ($raw === false) {
                throw new RuntimeException('Binding marker missing; run module:install queue.');
            }
            if ($raw !== null && json_decode((string) $raw, true, 64, JSON_THROW_ON_ERROR) != $binding) {
                throw new LogicException('Target binding is immutable.');
            }
            $this->query(
                'UPDATE mammu_queue_outbox_binding SET binding=? WHERE singleton=1',
                [json_encode($binding, JSON_THROW_ON_ERROR)],
            );
        });
    }

    public function verifyOutboxReceipts(array $identity, array $entries): void {
        $this->transaction(fn () => $this->checkOutboxReceipts($identity, $entries, false));
    }

    public function compactOutboxReceipts(string $operationId, array $identity, array $entries): void {
        OutboxControl::deleting($operationId, $identity, $entries, function () use ($identity, $entries): void {
            $this->transaction(function () use ($identity, $entries): void {
                $this->checkOutboxReceipts($identity, $entries, true);
                foreach ($entries as $entry) {
                    $this->query('DELETE FROM mammu_queue_outbox_receipts WHERE id=?', [$entry['id']]);
                }
            });
        }, $this->config, $this->dbConfigs);
    }

    public function executionId(array $job): string {
        return (string) $this->query(
            'SELECT execution_id FROM mammu_queue_attempts WHERE job_id=? AND token=?',
            [$job['id'], $job['token']],
        )->fetchColumn();
    }

    public function configureQueue(string $queue, int $concurrency, int $rate, int $windowSeconds = 60): void {
        Stores::policy($queue, $concurrency, $rate, $windowSeconds);
        $this->query(
            'INSERT INTO mammu_queue_controls (queue,concurrency_limit,rate_limit,window_seconds) VALUES (?,?,?,?)
            ON DUPLICATE KEY UPDATE concurrency_limit=VALUES(concurrency_limit),rate_limit=VALUES(rate_limit),window_seconds=VALUES(window_seconds)',
            [$queue, $concurrency, $rate, $windowSeconds],
        );
    }

    public function enqueueGroup(string $id, array $jobs, bool $chain, bool $failFast): void {
        $this->transaction(function () use ($id, $jobs, $chain, $failFast): void {
            $queue = $jobs[0]['context']->queue;
            $this->lockQueue($queue);
            $this->query(
                'INSERT INTO mammu_queue_groups (id,queue,fail_fast,created_at) VALUES (?,?,?,UTC_TIMESTAMP(6))',
                [$id, $queue, (int) $failFast],
            );
            $previous = null;
            foreach ($jobs as $entry) {
                $job = $this->insert($entry['context'], $entry['payload'], $entry['config'], 0, null);
                $this->query(
                    'INSERT INTO mammu_queue_members (job_id,group_id,predecessor_id) VALUES (?,?,?)',
                    [$job->jobId, $id, $chain ? $previous : null],
                );
                $previous = $job->jobId;
            }
        });
    }

    public function group(string $id): ?array {
        $group = $this->query(
            'SELECT id,queue,cancelled,fail_fast FROM mammu_queue_groups WHERE id=?',
            [$id],
        )->fetch(PDO::FETCH_ASSOC);
        if (!is_array($group)) {
            return null;
        }
        $group['cancelled'] = (bool) $group['cancelled'];
        $group['failFast'] = (bool) $group['fail_fast'];
        unset($group['fail_fast']);
        $group['jobs'] = $this->query(
            'SELECT j.id,j.state FROM mammu_queue_members m JOIN mammu_queue_jobs j ON j.id=m.job_id WHERE m.group_id=? ORDER BY j.id',
            [$id],
        )->fetchAll(PDO::FETCH_ASSOC);

        return $group;
    }

    public function cancelGroup(string $id): bool {
        $group = $this->group($id);
        if ($group === null) {
            return false;
        }

        /** @var bool */
        return $this->transaction(function () use ($id, $group): bool {
            $this->lockQueue((string) $group['queue']);
            $changed = $this->query('UPDATE mammu_queue_groups SET cancelled=1 WHERE id=? AND cancelled=0', [$id])->rowCount();
            $this->settleGroups((string) $group['queue']);

            return $changed === 1;
        });
    }

    public function startWorker(string $queue): string {
        Config::queueName($queue);
        $id = bin2hex(random_bytes(16));
        $this->query(
            'INSERT INTO mammu_queue_workers (id,queue,pid,started_at,heartbeat_at) VALUES (?,?,?,UTC_TIMESTAMP(6),UTC_TIMESTAMP(6))',
            [$id, $queue, getmypid()],
        );

        return $id;
    }

    public function touchWorker(string $id, bool $processed = false): void {
        $this->query(
            'UPDATE mammu_queue_workers SET heartbeat_at=UTC_TIMESTAMP(6),processed=processed+? WHERE id=?',
            [(int) $processed, $id],
        );
    }

    public function stopWorker(string $id): void {
        $this->query(
            'UPDATE mammu_queue_workers SET stopped_at=UTC_TIMESTAMP(6),heartbeat_at=UTC_TIMESTAMP(6) WHERE id=?',
            [$id],
        );
    }

    /**
     * Short transaction; no handler is executed under lock.
     */
    public function reserve(string $queue, string $workerId, int $leaseSeconds): ?array {
        Config::queueName($queue);
        if ($leaseSeconds < 3 || $leaseSeconds > 3600) {
            throw new InvalidArgumentException('Invalid lease seconds.');
        }

        $this->recover($queue);
        $this->query('INSERT IGNORE INTO mammu_queue_controls (queue) VALUES (?)', [$queue]);

        /** @var array<string, mixed>|null */
        return $this->transaction(function () use ($queue, $workerId, $leaseSeconds): ?array {
            $policy = $this->query('SELECT * FROM mammu_queue_controls WHERE queue=? FOR UPDATE', [$queue])->fetch(PDO::FETCH_ASSOC);
            if (!is_array($policy)) {
                return null;
            }
            if (
                $policy['concurrency_limit']
                && (int) $this->query(
                    "SELECT COUNT(*) FROM mammu_queue_jobs WHERE queue=? AND state='reserved' AND lease_until>UTC_TIMESTAMP(6)",
                    [$queue],
                )->fetchColumn() >= (int) $policy['concurrency_limit']
            ) {
                return null;
            }
            if (
                $policy['rate_limit']
                && (int) $this->query(
                    'SELECT COUNT(*) FROM mammu_queue_attempts a JOIN mammu_queue_jobs j ON j.id=a.job_id
                    WHERE j.queue=? AND a.started_at>TIMESTAMPADD(SECOND,-?,UTC_TIMESTAMP(6))',
                    [$queue, $policy['window_seconds']],
                )->fetchColumn() >= (int) $policy['rate_limit']
            ) {
                return null;
            }

            $job = $this->query(
                "SELECT j.* FROM mammu_queue_jobs j WHERE j.queue=? AND j.state='pending'
                AND j.available_at<=UTC_TIMESTAMP(6) AND NOT EXISTS (
                    SELECT 1 FROM mammu_queue_members m JOIN mammu_queue_jobs p ON p.id=m.predecessor_id
                    WHERE m.job_id=j.id AND p.state<>'completed')
                ORDER BY j.priority DESC,j.available_at,j.id LIMIT 1 FOR UPDATE SKIP LOCKED",
                [$queue],
            )->fetch(PDO::FETCH_ASSOC);
            if (!is_array($job)) {
                return null;
            }

            $job['token'] = bin2hex(random_bytes(16));
            $job['execution_id'] = bin2hex(random_bytes(16));
            $job['worker_id'] = $workerId;
            $job['attempt'] = (int) $job['attempt'] + 1;

            $this->query(
                "UPDATE mammu_queue_jobs SET state='reserved',attempt=?,token=?,worker_id=?,
                lease_until=TIMESTAMPADD(SECOND,?,UTC_TIMESTAMP(6)) WHERE id=?",
                [$job['attempt'], $job['token'], $workerId, $leaseSeconds, $job['id']],
            );
            $this->query(
                "INSERT INTO mammu_queue_attempts (execution_id,job_id,attempt,worker_id,token,started_at,wait_ms,outcome)
                SELECT ?,id,attempt,worker_id,token,UTC_TIMESTAMP(6),GREATEST(0,TIMESTAMPDIFF(MICROSECOND,available_at,UTC_TIMESTAMP(6)) DIV 1000),'running'
                FROM mammu_queue_jobs WHERE id=?",
                [$job['execution_id'], $job['id']],
            );

            return $job;
        });
    }

    /**
     * Bounded recovery; invalidates the old token before re-reserving.
     */
    public function recover(string $queue): int {
        Config::queueName($queue);

        /** @var int */
        return $this->transaction(function () use ($queue): int {
            $this->lockQueue($queue);
            $jobs = $this->query(
                "SELECT * FROM mammu_queue_jobs WHERE queue=? AND state='reserved' AND lease_until<=UTC_TIMESTAMP(6)
                ORDER BY lease_until LIMIT 100 FOR UPDATE SKIP LOCKED",
                [$queue],
            )->fetchAll(PDO::FETCH_ASSOC);
            foreach ($jobs as $job) {
                $this->endAttempt($job, 'abandoned', 'lease_expired');
                $state = $job['cancel_requested'] ? 'cancelled' : ($job['attempt'] >= $job['max_attempts'] ? 'failed' : 'pending');
                $this->query(
                    "UPDATE mammu_queue_jobs SET state=?,token=NULL,worker_id=NULL,lease_until=NULL,
                    available_at=UTC_TIMESTAMP(6),finished_at=IF(?='pending',NULL,UTC_TIMESTAMP(6)) WHERE id=?",
                    [$state, $state, $job['id']],
                );
            }
            $this->settleGroups($queue);

            return count($jobs);
        });
    }

    /**
     * False indicates ownership loss; supervisor must terminate the child.
     */
    public function heartbeat(array $job, int $leaseSeconds): bool {
        if ($leaseSeconds < 3 || $leaseSeconds > 3600) {
            throw new InvalidArgumentException('Invalid lease seconds.');
        }
        $stmt = $this->query(
            "UPDATE mammu_queue_jobs SET lease_until=TIMESTAMPADD(SECOND,?,UTC_TIMESTAMP(6))
            WHERE id=? AND token=? AND state='reserved' AND lease_until>UTC_TIMESTAMP(6)",
            [$leaseSeconds, $job['id'], $job['token']],
        );

        return $stmt->rowCount() === 1;
    }

    public function cancellationRequested(array $job): bool {
        return (bool) $this->query(
            'SELECT cancel_requested FROM mammu_queue_jobs WHERE id=? AND token=?',
            [$job['id'], $job['token']],
        )->fetchColumn();
    }

    public function cancel(string $id): bool {
        $current = $this->job($id);
        if ($current === null) {
            return false;
        }

        /** @var bool */
        return $this->transaction(function () use ($id, $current): bool {
            $this->lockQueue((string) $current['queue']);
            $changed = $this->query(
                "UPDATE mammu_queue_jobs SET cancel_requested=1,
                finished_at=IF(state='pending',UTC_TIMESTAMP(6),finished_at),state=IF(state='pending','cancelled',state)
                WHERE id=? AND state IN ('pending','reserved') AND cancel_requested=0",
                [$id],
            )->rowCount();
            $this->settleGroups((string) $current['queue']);

            return $changed === 1;
        });
    }

    /**
     * No consumer messages. Retry requires a valid token.
     */
    public function finish(array $job, string $outcome, string $reason, int $backoffSeconds): bool {
        if (
            !in_array($outcome, ['success', 'failure', 'cancelled'], true)
            || !in_array($reason, ['completed', 'handler_error', 'timeout', 'cancelled', 'shutdown', 'process_exit', 'invalid_job'], true)
            || $backoffSeconds < 1
            || $backoffSeconds > 3600
        ) {
            throw new InvalidArgumentException('Invalid attempt outcome.');
        }

        $queue = $this->job((string) $job['id'])['queue'] ?? null;
        if (!is_string($queue)) {
            return false;
        }

        /** @var bool */
        return $this->transaction(function () use ($job, $outcome, $reason, $backoffSeconds, $queue): bool {
            $this->lockQueue($queue);
            $current = $this->query(
                "SELECT * FROM mammu_queue_jobs WHERE id=? AND token=? AND state='reserved'
                AND lease_until>UTC_TIMESTAMP(6) FOR UPDATE",
                [$job['id'], $job['token']],
            )->fetch(PDO::FETCH_ASSOC);
            if (!is_array($current)) {
                return false;
            }
            if ($current['cancel_requested']) {
                $outcome = 'cancelled';
                $reason = 'cancelled';
            }
            $this->endAttempt($current, $outcome, $reason);
            $state = $outcome === 'success'
                ? 'completed'
                : ($outcome === 'cancelled'
                    ? 'cancelled'
                    : ((int) $current['attempt'] < (int) $current['max_attempts'] ? 'pending' : 'failed'));
            $cap = min(3600, $backoffSeconds * (2 ** min(10, (int) $current['attempt'] - 1)));
            $delay = random_int((int) ceil($cap / 2), (int) $cap);
            $this->query(
                "UPDATE mammu_queue_jobs SET state=?,token=NULL,worker_id=NULL,lease_until=NULL,
                available_at=TIMESTAMPADD(SECOND,?,UTC_TIMESTAMP(6)),finished_at=IF(?='pending',NULL,UTC_TIMESTAMP(6)) WHERE id=?",
                [$state, $delay, $state, $job['id']],
            );
            $this->settleGroups($queue);

            return true;
        });
    }

    /**
     * Aggregates without sampling; result never includes payload.
     */
    public function status(string $queue): array {
        Config::queueName($queue);
        $counts = $this->query('SELECT state,COUNT(*) AS total FROM mammu_queue_jobs WHERE queue=? GROUP BY state', [$queue])->fetchAll(PDO::FETCH_KEY_PAIR);
        $age = $this->query("SELECT MAX(GREATEST(0,TIMESTAMPDIFF(SECOND,created_at,UTC_TIMESTAMP(6)))) FROM mammu_queue_jobs WHERE queue=? AND state='pending'", [$queue])->fetchColumn();
        $attempts = $this->query(
            "SELECT COUNT(*) AS attempts,SUM(a.outcome='abandoned') AS abandoned,
            SUM(a.outcome='success' AND a.finished_at>=UTC_TIMESTAMP(6)-INTERVAL 1 MINUTE) AS completedLastMinute,
            AVG(a.wait_ms) AS avgWaitMs,AVG(a.duration_ms) AS avgDurationMs FROM mammu_queue_attempts a
            JOIN mammu_queue_jobs j ON j.id=a.job_id WHERE j.queue=?",
            [$queue],
        )->fetch(PDO::FETCH_ASSOC);
        $active = $this->query(
            'SELECT COUNT(*) FROM mammu_queue_workers WHERE queue=? AND stopped_at IS NULL
            AND heartbeat_at>=UTC_TIMESTAMP(6)-INTERVAL 10 SECOND',
            [$queue],
        )->fetchColumn();
        $expired = $this->query(
            "SELECT COUNT(*) FROM mammu_queue_jobs WHERE queue=? AND state='reserved' AND lease_until<=UTC_TIMESTAMP(6)",
            [$queue],
        )->fetchColumn();

        return [
            'queue' => $queue,
            'states' => array_map('intval', $counts),
            'oldestPendingSeconds' => $age === null ? null : (int) $age,
            'activeWorkers' => (int) $active,
            'expiredReservations' => (int) $expired,
        ] + (is_array($attempts) ? $attempts : []);
    }

    /**
     * Terminal jobs only; cascading attempts; pending/reserved are never pruned.
     */
    public function prune(int $days, int $limit = 1000): int {
        if ($days < 1 || $days > 36500 || $limit < 1 || $limit > 10000) {
            throw new InvalidArgumentException('Invalid retention.');
        }
        $this->query(
            "DELETE FROM mammu_queue_groups WHERE id IN (SELECT id FROM (
            SELECT g.id FROM mammu_queue_groups g WHERE NOT EXISTS (SELECT 1 FROM mammu_queue_members m
                JOIN mammu_queue_jobs j ON j.id=m.job_id WHERE m.group_id=g.id
                AND (j.finished_at IS NULL OR j.finished_at>=UTC_TIMESTAMP(6)-INTERVAL ? DAY)) LIMIT {$limit}
            ) expired)",
            [$days],
        );
        $count = $this->query(
            "DELETE FROM mammu_queue_jobs WHERE state IN ('completed','failed','cancelled')
            AND finished_at<UTC_TIMESTAMP(6)-INTERVAL ? DAY
            AND NOT EXISTS (SELECT 1 FROM mammu_queue_members m WHERE m.job_id=mammu_queue_jobs.id) LIMIT {$limit}",
            [$days],
        )->rowCount();
        $this->query("DELETE FROM mammu_queue_workers WHERE heartbeat_at<UTC_TIMESTAMP(6)-INTERVAL ? DAY LIMIT {$limit}", [$days]);

        return $count;
    }

    public function job(string $id): ?array {
        $job = $this->query('SELECT * FROM mammu_queue_jobs WHERE id=?', [$id])->fetch(PDO::FETCH_ASSOC);
        if (is_array($job)) {
            $job['attempts'] = $this->query(
                'SELECT execution_id,attempt,worker_id,started_at,finished_at,wait_ms,duration_ms,outcome,reason
                FROM mammu_queue_attempts WHERE job_id=? ORDER BY attempt',
                [$id],
            )->fetchAll(PDO::FETCH_ASSOC);

            return $job;
        }

        return null;
    }

    /**
     * @param array<string, mixed> $payload
     * @param array<string, mixed> $config
     */
    private function insert(JobContext $context, array $payload, array $config, int $delay, ?string $dedup): EnqueuedJob {
        $hash = $dedup === null ? null : hash('sha256', $context->queue . "\0" . $dedup);
        try {
            $this->query(
                'INSERT INTO mammu_queue_jobs
                (id,name,version,queue,priority,payload,correlation_id,parent_execution_id,origin_request_id,
                state,available_at,max_attempts,timeout_seconds,dedup_hash,created_at)
                VALUES (?,?,?,?,?,?,?,?,?,\'pending\',TIMESTAMPADD(SECOND,?,UTC_TIMESTAMP(6)),?,?,?,UTC_TIMESTAMP(6))',
                [
                    $context->jobId,
                    $context->name,
                    $context->version,
                    $context->queue,
                    $context->priority,
                    json_encode($payload, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION),
                    $context->correlationId,
                    $context->parentExecutionId,
                    $context->originRequestId,
                    $delay,
                    $config['maxAttempts'],
                    $config['timeoutSeconds'],
                    $hash,
                ],
            );
        } catch (PDOException $e) {
            if ($e->getCode() !== '23000' || $hash === null) {
                throw $e;
            }
            $existing = $this->query('SELECT id,correlation_id FROM mammu_queue_jobs WHERE dedup_hash=?', [$hash])->fetch(PDO::FETCH_ASSOC);
            if (!is_array($existing)) {
                throw $e;
            }

            return new EnqueuedJob((string) $existing['id'], (string) $existing['correlation_id'], true);
        }

        return new EnqueuedJob($context->jobId, $context->correlationId);
    }

    /**
     * @param array<string, mixed> $identity
     * @param list<array<string, mixed>> $entries
     */
    private function checkOutboxReceipts(array $identity, array $entries, bool $allowMissing): void {
        if ($this->outboxBinding(true) != $identity['binding'] || $identity['binding']['location'] !== $this->outboxLocation()) {
            throw new LogicException('Divergent receipt target.');
        }
        foreach ($entries as $entry) {
            $row = $this->query(
                'SELECT fingerprint,source_id,generation FROM mammu_queue_outbox_receipts WHERE id=? FOR UPDATE',
                [$entry['id']],
            )->fetch(PDO::FETCH_ASSOC);
            if (!is_array($row) && $allowMissing) {
                continue;
            }
            if (
                !is_array($row)
                || $row['fingerprint'] !== $entry['fingerprint']
                || $row['source_id'] !== $identity['sourceId']
                || $row['generation'] !== $identity['generation']
            ) {
                throw new LogicException('Receipt missing or divergent from manifest/generation.');
            }
        }
    }

    /**
     * Same lock before any member: avoids lock inversion under concurrent failFast.
     */
    private function lockQueue(string $queue): void {
        $this->query('INSERT INTO mammu_queue_controls (queue) VALUES (?) ON DUPLICATE KEY UPDATE queue=VALUES(queue)', [$queue]);
    }

    /**
     * Terminal failure cancels pending jobs and requests stop for already reserved jobs.
     */
    private function settleGroups(string $queue): void {
        $this->query(
            "UPDATE mammu_queue_groups g SET cancelled=1 WHERE queue=? AND fail_fast=1 AND cancelled=0 AND EXISTS (
            SELECT 1 FROM mammu_queue_members m JOIN mammu_queue_jobs j ON j.id=m.job_id
            WHERE m.group_id=g.id AND j.state IN ('failed','cancelled'))",
            [$queue],
        );
        $this->query(
            "UPDATE mammu_queue_jobs j JOIN mammu_queue_members m ON m.job_id=j.id
            JOIN mammu_queue_groups g ON g.id=m.group_id SET j.cancel_requested=1,
            j.finished_at=IF(j.state='pending',UTC_TIMESTAMP(6),j.finished_at),
            j.state=IF(j.state='pending','cancelled',j.state)
            WHERE g.queue=? AND g.cancelled=1 AND j.state IN ('pending','reserved') AND j.cancel_requested=0",
            [$queue],
        );
    }

    /**
     * @param array<string, mixed> $job
     */
    private function endAttempt(array $job, string $outcome, string $reason): void {
        $this->query(
            'UPDATE mammu_queue_attempts SET outcome=?,reason=?,finished_at=UTC_TIMESTAMP(6),
            duration_ms=GREATEST(0,TIMESTAMPDIFF(MICROSECOND,started_at,UTC_TIMESTAMP(6)) DIV 1000)
            WHERE job_id=? AND token=? AND finished_at IS NULL',
            [$outcome, $reason, $job['id'], $job['token']],
        );
    }

    /**
     * @param list<mixed> $params
     */
    private function query(string $sql, array $params = []): PDOStatement {
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);

        return $stmt;
    }

    private function transaction(Closure $operation): mixed {
        if ($this->pdo->inTransaction()) {
            throw new LogicException('Operational transaction already active.');
        }
        $this->pdo->beginTransaction();
        try {
            $result = $operation();
            $this->pdo->commit();

            return $result;
        } catch (Throwable $e) {
            // @phpstan-ignore if.alwaysFalse
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }
}
