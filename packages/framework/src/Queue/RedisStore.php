<?php

declare(strict_types=1);

namespace Mammu\Queue;

use Closure;
use InvalidArgumentException;
use LogicException;
use Redis;
use RedisException;
use RuntimeException;
use Throwable;

/** Backend standalone limitado a 16 MiB por namespace; ver ADR 03-redis-controles. */
final class RedisStore implements Store, OutboxReceiptStore {
    private bool $usable = true;
    private const MAX_BYTES = 16777216;

    /** @param array<string, mixed> $config
     * @param array<string, mixed> $dbConfigs */
    private function __construct(
        private Redis $redis,
        private string $key,
        private string $location,
        private readonly array $config,
        private readonly array $dbConfigs,
    ) {
    }

    /** @param array<string, mixed> $config
     * @param array<string, mixed> $dbConfigs */
    private static function connect(array $config, array $dbConfigs = []): self {
        if (!extension_loaded('redis') || (version_compare(phpversion('redis'), '6.3.0', '<') || version_compare(phpversion('redis'), '7.0.0', '>='))) {
            throw new RuntimeException('Queue Redis requer ext-redis ^6.3 (PhpRedis)');
        }
        $options = $config['redis'] ?? [];
        if (!is_array($options) || !is_string($options['host'] ?? null) || !is_string($options['namespace'] ?? null)
            || preg_match('/\A[a-z][a-z0-9_-]{0,63}\z/', $options['namespace']) !== 1) {
            throw new InvalidArgumentException('Configure queue.redis.host e namespace exclusivo');
        }
        $port = $options['port'] ?? 6379;
        $database = $options['database'] ?? 0;
        if (!is_int($port) || $port < 1 || $port > 65535 || !is_int($database) || $database < 0 || $database > 15) {
            throw new InvalidArgumentException('Porta/database Redis inválidos');
        }
        $redis = new Redis();
        try {
            if (!$redis->connect($options['host'], $port, 2, null, 0, 2)) {
                throw new RuntimeException('Conexão Redis indisponível');
            }
            $redis->setOption(Redis::OPT_SERIALIZER, Redis::SERIALIZER_NONE);
            $redis->setOption(Redis::OPT_MAX_RETRIES, 0);
            if (isset($options['password']) && !$redis->auth(isset($options['username']) ? [$options['username'], $options['password']] : $options['password'])) {
                throw new RuntimeException('Autenticação Redis indisponível');
            }
            if (!$redis->select($database)) {
                throw new RuntimeException('Database Redis indisponível');
            }
            $version = $redis->info('server')['redis_version'] ?? '';
            if (version_compare($version, '7.2.0', '<') || version_compare($version, '8.0.0', '>=')) {
                throw new RuntimeException('Queue Redis requer servidor 7.2–7.x standalone');
            }
            foreach (['appendonly' => 'yes', 'appendfsync' => 'always', 'no-appendfsync-on-rewrite' => 'no', 'maxmemory-policy' => 'noeviction'] as $name => $required) {
                if (($redis->config('GET', $name)[$name] ?? null) !== $required) {
                    throw new RuntimeException('Durabilidade Redis requer ' . $name . '=' . $required);
                }
            }
            if (($redis->info('cluster')['cluster_enabled'] ?? 0) || ($redis->info('replication')['role'] ?? '') !== 'master'
                || ($redis->info('persistence')['aof_last_write_status'] ?? '') !== 'ok') {
                throw new RuntimeException('Redis requer primary standalone com AOF saudável');
            }
        } catch (RedisException) {
            // Nunca vazar host, credenciais, payload ou resposta bruta do servidor.
            throw new RuntimeException('Queue Redis indisponível; verifique conexão, ACL e persistência');
        }
        return new self($redis, 'mammu_queue:' . $options['namespace'] . ':state', 'redis:' . hash('sha256', json_encode([$options['host'], $port, $database, $options['namespace']], JSON_THROW_ON_ERROR)), $config, $dbConfigs);
    }

    /** @param array<string, mixed> $config
     * @param array<string, mixed> $dbConfigs */
    public static function open(array $config, array $dbConfigs = []): self {
        $store = self::connect($config, $dbConfigs);
        $store->read();
        return $store;
    }

    /** @param array<string, mixed> $config */
    public static function install(array $config): void {
        $store = self::connect($config);
        $state = ['schema' => 1, 'jobs' => [], 'attempts' => [], 'workers' => [], 'receipts' => [], 'policies' => [], 'groups' => [], 'outboxBinding' => null, 'receiptOrigins' => []];
        $store->redis->set($store->key, json_encode($state, JSON_THROW_ON_ERROR), ['nx']);
        $store->mutate(function (&$s): void { $s += ['outboxBinding' => null, 'receiptOrigins' => []]; });
    }

    /** @return array<string, mixed> */
    private function read(): array {
        if (!$this->usable) {
            throw new RuntimeException('Conexão Queue Redis inválida após falha; reconcilie e abra outra conexão');
        }
        $raw = $this->redis->get($this->key);
        if ($raw === false) {
            throw new RuntimeException('Schema Queue Redis ausente; execute module:install queue explicitamente');
        }
        $state = json_decode($raw, true, 64, JSON_THROW_ON_ERROR);
        if (($state['schema'] ?? null) !== 1) {
            throw new RuntimeException('Schema Queue Redis incompatível; upgrade explícito necessário');
        }
        return $state;
    }

    private function mutate(Closure $operation): mixed {
        try {
            for ($retry = 0; $retry < 100; $retry++) {
                $this->redis->watch($this->key);
                try {
                    $state = $this->read();
                    [$seconds, $micros] = $this->redis->time();
                    $result = $operation($state, (float) $seconds + (float) $micros / 1e6);
                    $json = json_encode($state, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
                    if (strlen($json) > self::MAX_BYTES) {
                        throw new RuntimeException('Capacidade Queue Redis de 16 MiB excedida; prune/capacidade exigem intervenção');
                    }
                } catch (Throwable $e) {
                    $this->redis->unwatch();
                    throw $e;
                }
                $this->redis->multi();
                $this->redis->set($this->key, $json);
                $committed = $this->redis->exec();
                if ($committed !== false) {
                    if ($committed !== [true]) {
                        throw new RuntimeException('Commit Queue Redis recusado');
                    }
                    return $result;
                }
                usleep(random_int(1000, 5000));
            }
        } catch (RedisException) {
            $this->usable = false;
            try {
                $this->redis->close();
            } catch (Throwable) {
            }
            throw new RuntimeException('Operação Queue Redis falhou; resultado pode ser incerto, reconcilie antes de repetir');
        }
        throw new RuntimeException('Contenção Queue Redis; tente novamente com identidade estável');
    }

    /** @param array<string, mixed> $state
     * @param array<string, mixed> $payload
     * @param array<string, mixed> $config */
    private function insert(array &$state, float $now, JobContext $context, array $payload, array $config, int $delay, ?string $dedup): EnqueuedJob {
        $hash = $dedup === null ? null : hash('sha256', $context->queue . "\0" . $dedup);
        foreach ($state['jobs'] as $job) {
            if ($hash !== null && $job['dedup_hash'] === $hash) {
                return new EnqueuedJob($job['id'], $job['correlation_id'], true);
            }
        }
        if (isset($state['jobs'][$context->jobId])) {
            throw new LogicException('Job ID duplicado');
        }
        $state['jobs'][$context->jobId] = ['id' => $context->jobId, 'name' => $context->name, 'version' => $context->version,
            'queue' => $context->queue, 'priority' => $context->priority, 'payload' => json_encode($payload, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION),
            'correlation_id' => $context->correlationId, 'parent_execution_id' => $context->parentExecutionId, 'origin_request_id' => $context->originRequestId,
            'state' => 'pending', 'available_at' => $now + $delay, 'created_at' => $now, 'finished_at' => null,
            'attempt' => 0, 'max_attempts' => $config['maxAttempts'], 'timeout_seconds' => $config['timeoutSeconds'],
            'token' => null, 'worker_id' => null, 'lease_until' => null, 'cancel_requested' => 0, 'dedup_hash' => $hash];
        return new EnqueuedJob($context->jobId, $context->correlationId);
    }

    public function enqueue(JobContext $context, array $payload, array $config, int $delay, ?string $dedup): EnqueuedJob {
        return $this->mutate(fn (&$s, $now) => $this->insert($s, $now, $context, $payload, $config, $delay, $dedup));
    }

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
        if ($binding !== null && $binding['location'] !== $this->location) {
            throw new LogicException('Localização Redis divergente; restore em quarentena');
        }
        return OutboxControl::publish($binding, $envelope, fn () => $this->mutate(function (&$s, $now) use ($binding, $envelope, $context, $fingerprint): EnqueuedJob {
            if (($s['outboxBinding'] ?? null) != $binding) {
                throw new LogicException('Binding alterado durante publicação; reconcilie antes de repetir');
            }
            if (isset($s['receipts'][$context->jobId])) {
                if (!hash_equals($s['receipts'][$context->jobId], $fingerprint)) {
                    throw new LogicException('Identidade outbox reutilizada com conteúdo diferente');
                }
                return new EnqueuedJob($context->jobId, $context->correlationId, true);
            }
            $s['receipts'][$context->jobId] = $fingerprint;
            if (isset($envelope['outboxIdentity'])) {
                $s['receiptOrigins'][$context->jobId] = [$envelope['outboxIdentity']['sourceId'], $envelope['outboxIdentity']['generation']];
            }
            return $this->insert($s, $now, $context, $envelope['payload'], $envelope, $envelope['delaySeconds'], null);
        }), $this->config, $this->dbConfigs);
    }

    public function outboxLocation(): string {
        return $this->location;
    }
    public function outboxBinding(): ?array {
        return $this->read()['outboxBinding'] ?? null;
    }

    public function bindOutbox(array $binding): void {
        OutboxControl::configured($this->config, $this->dbConfigs)->assertBinding($binding);
        if (($binding['location'] ?? null) !== $this->location) {
            throw new LogicException('Localização Redis divergente');
        }
        $this->mutate(function (&$s) use ($binding): void {
            if (!array_key_exists('outboxBinding', $s) || !array_key_exists('receiptOrigins', $s)) {
                throw new RuntimeException('Upgrade Redis explícito necessário: module:install queue');
            }
            if ($s['outboxBinding'] !== null && $s['outboxBinding'] != $binding) {
                throw new LogicException('Binding Redis é imutável');
            }
            $s['outboxBinding'] = $binding;
        });
    }

    /** @param array<string, mixed> $s
     * @param array<string, mixed> $identity
     * @param list<array<string, mixed>> $entries */
    private function checkOutboxReceipts(array $s, array $identity, array $entries, bool $allowMissing): void {
        if (($s['outboxBinding'] ?? null) != $identity['binding'] || $identity['binding']['location'] !== $this->location) {
            throw new LogicException('Destino Redis divergente');
        }
        foreach ($entries as $entry) {
            if (!isset($s['receipts'][$entry['id']]) && $allowMissing) {
                continue;
            }
            if (($s['receipts'][$entry['id']] ?? null) !== $entry['fingerprint'] || ($s['receiptOrigins'][$entry['id']] ?? null) !== [$identity['sourceId'], $identity['generation']]) {
                throw new LogicException('Recibo Redis ausente ou divergente do manifesto/geração');
            }
        }
    }

    public function verifyOutboxReceipts(array $identity, array $entries): void {
        $this->checkOutboxReceipts($this->read(), $identity, $entries, false);
    }

    public function compactOutboxReceipts(string $operationId, array $identity, array $entries): void {
        OutboxControl::deleting($operationId, $identity, $entries, function () use ($identity, $entries): void {
            $this->mutate(function (&$s) use ($identity, $entries): void {
                $this->checkOutboxReceipts($s, $identity, $entries, true);
                foreach ($entries as $entry) {
                    unset($s['receipts'][$entry['id']], $s['receiptOrigins'][$entry['id']]);
                }
            });
        }, $this->config, $this->dbConfigs);
    }

    public function startWorker(string $queue): string {
        Config::queueName($queue);
        $id = bin2hex(random_bytes(16));
        return $this->mutate(function (&$s, $now) use ($id, $queue): string {
            $s['workers'][$id] = ['queue' => $queue, 'pid' => getmypid(), 'started_at' => $now, 'heartbeat_at' => $now, 'stopped_at' => null, 'processed' => 0];
            return $id;
        });
    }

    public function touchWorker(string $id, bool $processed = false): void {
        $this->mutate(function (&$s, $now) use ($id, $processed): void {
            if (isset($s['workers'][$id])) {
                $s['workers'][$id]['heartbeat_at'] = $now;
                $s['workers'][$id]['processed'] += (int) $processed;
            }
        });
    }

    public function stopWorker(string $id): void {
        $this->mutate(function (&$s, $now) use ($id): void {
            if (isset($s['workers'][$id])) {
                $s['workers'][$id]['stopped_at'] = $now;
                $s['workers'][$id]['heartbeat_at'] = $now;
            }
        });
    }

    public function configureQueue(string $queue, int $concurrency, int $rate, int $windowSeconds = 60): void {
        Stores::policy($queue, $concurrency, $rate, $windowSeconds);
        $this->mutate(function (&$s) use ($queue, $concurrency, $rate, $windowSeconds): void {
            $s['policies'][$queue] = compact('concurrency', 'rate', 'windowSeconds');
        });
    }

    /** @param array<string, mixed> $s */
    private function settle(array &$s, float $now): void {
        foreach ($s['groups'] as &$group) {
            foreach ($group['ids'] as $id) {
                if ($group['fail_fast'] && in_array($s['jobs'][$id]['state'], ['failed', 'cancelled'], true)) {
                    $group['cancelled'] = true;
                }
            }
            if ($group['cancelled']) {
                foreach ($group['ids'] as $id) {
                    $job = &$s['jobs'][$id];
                    if (in_array($job['state'], ['pending', 'reserved'], true)) {
                        $job['cancel_requested'] = 1;
                        if ($job['state'] === 'pending') {
                            $job['state'] = 'cancelled';
                            $job['finished_at'] = $now;
                        }
                    }
                    unset($job);
                }
            }
        }
    }

    /** @param array<string, mixed> $s
     * @param array<string, mixed> $job */
    private function endAttempt(array &$s, array $job, float $now, string $outcome, string $reason): void {
        $attempt = &$s['attempts'][$job['execution_id']];
        $attempt['outcome'] = $outcome;
        $attempt['reason'] = $reason;
        $attempt['finished_at'] = $now;
        $attempt['duration_ms'] = max(0, (int) (($now - $attempt['started_at']) * 1000));
    }

    /** @param array<string, mixed> $s */
    private function recoverState(array &$s, float $now, string $queue): int {
        $count = 0;
        foreach ($s['jobs'] as &$job) {
            if ($count >= 100) {
                break;
            }
            if ($job['queue'] !== $queue || $job['state'] !== 'reserved' || $job['lease_until'] > $now) {
                continue;
            }
            $this->endAttempt($s, $job, $now, 'abandoned', 'lease_expired');
            $job['state'] = $job['cancel_requested'] ? 'cancelled' : ($job['attempt'] >= $job['max_attempts'] ? 'failed' : 'pending');
            $job['token'] = $job['worker_id'] = $job['lease_until'] = null;
            $job['available_at'] = $now;
            $job['finished_at'] = $job['state'] === 'pending' ? null : $now;
            $count++;
        }
        unset($job);
        $this->settle($s, $now);
        return $count;
    }

    public function recover(string $queue): int {
        Config::queueName($queue);
        return $this->mutate(fn (&$s, $now) => $this->recoverState($s, $now, $queue));
    }

    public function reserve(string $queue, string $workerId, int $leaseSeconds): ?array {
        Config::queueName($queue);
        if ($leaseSeconds < 3 || $leaseSeconds > 3600) {
            throw new InvalidArgumentException('Lease inválido');
        }
        return $this->mutate(function (&$s, $now) use ($queue, $workerId, $leaseSeconds): ?array {
            $this->recoverState($s, $now, $queue);
            $policy = $s['policies'][$queue] ?? ['concurrency' => 0, 'rate' => 0, 'windowSeconds' => 60];
            $active = count(array_filter($s['jobs'], fn ($j) => $j['queue'] === $queue && $j['state'] === 'reserved' && $j['lease_until'] > $now));
            $recent = count(array_filter($s['attempts'], fn ($a) => $a['queue'] === $queue && $a['started_at'] > $now - $policy['windowSeconds']));
            if (($policy['concurrency'] && $active >= $policy['concurrency']) || ($policy['rate'] && $recent >= $policy['rate'])) {
                return null;
            }
            $jobs = array_filter($s['jobs'], function ($j) use ($s, $queue, $now): bool {
                return $j['queue'] === $queue && $j['state'] === 'pending' && $j['available_at'] <= $now
                    && (!isset($j['predecessor_id']) || $s['jobs'][$j['predecessor_id']]['state'] === 'completed');
            });
            uasort($jobs, fn ($a, $b) => ($b['priority'] <=> $a['priority']) ?: ($a['available_at'] <=> $b['available_at']) ?: strcmp($a['id'], $b['id']));
            if (!$jobs) {
                return null;
            }
            $job = &$s['jobs'][array_key_first($jobs)];
            $job['state'] = 'reserved';
            $job['attempt']++;
            $job['token'] = bin2hex(random_bytes(16));
            $job['execution_id'] = bin2hex(random_bytes(16));
            $job['worker_id'] = $workerId;
            $job['lease_until'] = $now + $leaseSeconds;
            $s['attempts'][$job['execution_id']] = ['job_id' => $job['id'], 'queue' => $queue, 'token' => $job['token'],
                'execution_id' => $job['execution_id'], 'attempt' => $job['attempt'], 'worker_id' => $workerId,
                'started_at' => $now, 'finished_at' => null, 'outcome' => 'running', 'reason' => null,
                'wait_ms' => max(0, (int) (($now - $job['available_at']) * 1000)), 'duration_ms' => null];
            return $job;
        });
    }

    /** @param array<string, mixed>|null $current
     * @param array<string, mixed> $job */
    private function owned(?array $current, array $job, float $now): bool {
        return $current && $current['state'] === 'reserved' && $current['token'] === $job['token'] && $current['lease_until'] > $now;
    }

    public function heartbeat(array $job, int $leaseSeconds): bool {
        if ($leaseSeconds < 3 || $leaseSeconds > 3600) {
            throw new InvalidArgumentException('Lease inválido');
        }
        return $this->mutate(function (&$s, $now) use ($job, $leaseSeconds): bool {
            if (!$this->owned($s['jobs'][$job['id']] ?? null, $job, $now)) {
                return false;
            }
            $s['jobs'][$job['id']]['lease_until'] = $now + $leaseSeconds;
            return true;
        });
    }

    public function cancellationRequested(array $job): bool {
        $current = $this->job($job['id']);
        return $current && $current['token'] === $job['token'] && (bool) $current['cancel_requested'];
    }

    public function cancel(string $id): bool {
        return $this->mutate(function (&$s, $now) use ($id): bool {
            if (!isset($s['jobs'][$id]) || !in_array($s['jobs'][$id]['state'], ['pending', 'reserved'], true) || $s['jobs'][$id]['cancel_requested']) {
                return false;
            }
            $job = &$s['jobs'][$id];
            $job['cancel_requested'] = 1;
            if ($job['state'] === 'pending') {
                $job['state'] = 'cancelled';
                $job['finished_at'] = $now;
            }
            unset($job);
            $this->settle($s, $now);
            return true;
        });
    }

    public function finish(array $job, string $outcome, string $reason, int $backoffSeconds): bool {
        if (!in_array($outcome, ['success', 'failure', 'cancelled'], true)
            || !in_array($reason, ['completed', 'handler_error', 'timeout', 'cancelled', 'shutdown', 'process_exit', 'invalid_job'], true)
            || $backoffSeconds < 1 || $backoffSeconds > 3600) {
            throw new InvalidArgumentException('Resultado de tentativa inválido');
        }
        return $this->mutate(function (&$s, $now) use ($job, $outcome, $reason, $backoffSeconds): bool {
            if (!$this->owned($s['jobs'][$job['id']] ?? null, $job, $now)) {
                return false;
            }
            $current = &$s['jobs'][$job['id']];
            if ($current['cancel_requested']) {
                $outcome = 'cancelled';
                $reason = 'cancelled';
            }
            $this->endAttempt($s, $current, $now, $outcome, $reason);
            $current['state'] = $outcome === 'success' ? 'completed' : ($outcome === 'cancelled' ? 'cancelled' : ($current['attempt'] < $current['max_attempts'] ? 'pending' : 'failed'));
            $cap = min(3600, $backoffSeconds * (2 ** min(10, $current['attempt'] - 1)));
            $current['available_at'] = $now + random_int((int) ceil($cap / 2), (int) $cap);
            $current['finished_at'] = $current['state'] === 'pending' ? null : $now;
            $current['token'] = $current['worker_id'] = $current['lease_until'] = null;
            unset($current);
            $this->settle($s, $now);
            return true;
        });
    }

    public function job(string $id): ?array {
        $state = $this->read();
        $job = $state['jobs'][$id] ?? null;
        if ($job !== null) {
            $job['attempts'] = array_values(array_filter($state['attempts'], static fn ($attempt) => $attempt['job_id'] === $id));
            foreach ($job['attempts'] as &$attempt) {
                unset($attempt['token']);
            }
            unset($attempt);
        }
        return $job;
    }
    public function executionId(array $job): string {
        return $job['execution_id'];
    }

    public function status(string $queue): array {
        Config::queueName($queue);
        $s = $this->read();
        [$seconds, $micros] = $this->redis->time();
        $now = (float) $seconds + (float) $micros / 1e6;
        $jobs = array_filter($s['jobs'], fn ($j) => $j['queue'] === $queue);
        $attempts = array_filter($s['attempts'], fn ($a) => $a['queue'] === $queue);
        $pending = array_filter($jobs, fn ($j) => $j['state'] === 'pending');
        $durations = array_column($attempts, 'duration_ms');
        $durations = array_filter($durations, fn ($v) => $v !== null);
        return ['storageBytes' => strlen(json_encode($s, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION)),
            'capacityBytes' => self::MAX_BYTES, 'queue' => $queue, 'states' => array_count_values(array_column($jobs, 'state')),
            'oldestPendingSeconds' => $pending ? (int) ($now - min(array_column($pending, 'created_at'))) : null,
            'activeWorkers' => count(array_filter($s['workers'], fn ($w) => $w['queue'] === $queue && $w['stopped_at'] === null && $w['heartbeat_at'] >= $now - 10)),
            'expiredReservations' => count(array_filter($jobs, fn ($j) => $j['state'] === 'reserved' && $j['lease_until'] <= $now)),
            'attempts' => count($attempts), 'abandoned' => count(array_filter($attempts, fn ($a) => $a['outcome'] === 'abandoned')),
            'completedLastMinute' => count(array_filter($attempts, fn ($a) => $a['outcome'] === 'success' && $a['finished_at'] >= $now - 60)),
            'avgWaitMs' => $attempts ? array_sum(array_column($attempts, 'wait_ms')) / count($attempts) : null,
            'avgDurationMs' => $durations ? array_sum($durations) / count($durations) : null];
    }

    public function enqueueGroup(string $id, array $jobs, bool $chain, bool $failFast): void {
        $this->mutate(function (&$s, $now) use ($id, $jobs, $chain, $failFast): void {
            if (isset($s['groups'][$id])) {
                throw new LogicException('Grupo já existe');
            }
            $ids = [];
            $previous = null;
            foreach ($jobs as $entry) {
                $job = $this->insert($s, $now, $entry['context'], $entry['payload'], $entry['config'], 0, null);
                if ($chain && $previous !== null) {
                    $s['jobs'][$job->jobId]['predecessor_id'] = $previous;
                }
                $ids[] = $previous = $job->jobId;
            }
            $s['groups'][$id] = ['id' => $id, 'queue' => $jobs[0]['context']->queue, 'ids' => $ids, 'fail_fast' => $failFast, 'cancelled' => false];
        });
    }

    public function group(string $id): ?array {
        $s = $this->read();
        $group = $s['groups'][$id] ?? null;
        if (!$group) {
            return null;
        }
        $group['jobs'] = array_map(fn ($id) => ['id' => $id, 'state' => $s['jobs'][$id]['state']], $group['ids']);
        $group['failFast'] = $group['fail_fast'];
        unset($group['ids'], $group['fail_fast']);
        usort($group['jobs'], fn ($a, $b) => strcmp($a['id'], $b['id']));
        return $group;
    }

    public function cancelGroup(string $id): bool {
        return $this->mutate(function (&$s, $now) use ($id): bool {
            if (!isset($s['groups'][$id]) || $s['groups'][$id]['cancelled']) {
                return false;
            }
            $s['groups'][$id]['cancelled'] = true;
            $this->settle($s, $now);
            return true;
        });
    }

    public function prune(int $days, int $limit = 1000): int {
        if ($days < 1 || $days > 36500 || $limit < 1 || $limit > 10000) {
            throw new InvalidArgumentException('Retenção inválida');
        }
        return $this->mutate(function (&$s, $now) use ($days, $limit): int {
            $cutoff = $now - $days * 86400;
            $protected = [];
            foreach ($s['groups'] as $id => $group) {
                $keep = false;
                foreach ($group['ids'] as $jobId) {
                    $job = $s['jobs'][$jobId];
                    if ($job['finished_at'] === null || $job['finished_at'] >= $cutoff) {
                        $keep = true;
                    }
                }
                if ($keep) {
                    $protected = array_merge($protected, $group['ids']);
                } else {
                    unset($s['groups'][$id]);
                }
            }
            $count = 0;
            foreach ($s['jobs'] as $id => $job) {
                if ($count >= $limit) {
                    break;
                }
                if ($job['finished_at'] !== null && $job['finished_at'] < $cutoff && !in_array($id, $protected, true)) {
                    unset($s['jobs'][$id]);
                    $count++;
                }
            }
            foreach ($s['attempts'] as $id => $attempt) {
                if (!isset($s['jobs'][$attempt['job_id']])) {
                    unset($s['attempts'][$id]);
                }
            }
            $countWorkers = 0;
            foreach ($s['workers'] as $id => $worker) {
                if ($countWorkers < $limit && $worker['heartbeat_at'] < $cutoff) {
                    unset($s['workers'][$id]);
                    $countWorkers++;
                }
            }
            return $count;
        });
    }
}
