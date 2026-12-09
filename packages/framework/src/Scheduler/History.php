<?php

declare(strict_types=1);

namespace Mammu\Scheduler;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use Generator;
use InvalidArgumentException;
use LogicException;
use Mammu\Queue\Connection;
use Mammu\Queue\JobContext;
use Mammu\Queue\Outbox;
use Mammu\Queue\OutboxRelay;
use Mammu\Queue\Payload;
use Mammu\Queue\Registry;
use Mammu\Queue\Store;
use Mammu\Queue\Stores;
use PDO;
use PDOStatement;
use Throwable;

/** Estado operacional, independente do Monitor. Um lock transacional por scope. */
final class History {
    public readonly string $instanceId;
    /** @var array<string, mixed> */
    private array $config;

    /** @param array<string, mixed> $config */
    public function __construct(
        private PDO $pdo,
        private Store $target,
        array $config = ['enabled' => true],
        private ?Registry $jobs = null,
    ) {
        $this->config = Config::fromArray($config);
        Connection::check($pdo);
        $this->instanceId = bin2hex(random_bytes(16));
    }

    /** @param array<string, mixed> $schedulerConfig
     * @param array<string, mixed> $queueConfig
     * @param array<string, mixed> $dbConfigs */
    public static function open(array $schedulerConfig, array $queueConfig, array $dbConfigs = [], ?Registry $jobs = null): self {
        $config = Config::fromArray($schedulerConfig);
        $dbConfig = is_array($dbConfigs[$config['database']] ?? null) ? $dbConfigs[$config['database']] : null;

        return new self(Connection::open($dbConfig), Stores::open($queueConfig, $dbConfigs), $config, $jobs);
    }

    /** Planejamento, cursor e admissão são serializados; nenhum handler roda sob esse lock. */
    /** @return array<int, array<string, mixed>> */
    public function tick(Closure $plan, DateTimeImmutable $until, bool $advanceCursor = true, ?DateTimeImmutable $recoveryFrom = null): array {
        $results = $this->locked(function (array $scope) use ($plan, $until, $advanceCursor, $recoveryFrom): array {
            $cursor = $scope['cursor_at'] === null ? null : new DateTimeImmutable($scope['cursor_at'], new DateTimeZone('UTC'));
            if ($advanceCursor && $cursor !== null && $until < $cursor) {
                throw new LogicException('Relógio anterior ao cursor persistido');
            }
            $entries = $plan($cursor);
            $results = [];
            foreach ($entries as $entry) {
                $existing = $this->row($entry['occurrenceId']);
                if (!$existing) {
                    $this->execute(
                        'INSERT INTO mammu_scheduler_occurrences
                        (id,scope,task_id,task_version,scheduled_at,category,priority,definition,trigger_kind,actor,reason,parent_id,
                        instance_id,state,correlation_id,created_at,updated_at)
                        VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,\'waiting\',?,UTC_TIMESTAMP(6),UTC_TIMESTAMP(6))',
                        [$entry['occurrenceId'], $entry['scope'], $entry['taskId'], $entry['taskVersion'],
                            (new DateTimeImmutable($entry['scheduledAt']))->format('Y-m-d H:i:s'), $entry['category'], $entry['priority'],
                            json_encode($entry, JSON_THROW_ON_ERROR), $entry['trigger'] ?? 'automatic', $entry['actor'] ?? null,
                            $entry['reason'] ?? null, $entry['parentId'] ?? null, $this->instanceId, bin2hex(random_bytes(16))],
                    );
                }
                $results[] = ['taskId' => $entry['taskId'], 'occurrenceId' => $entry['occurrenceId'],
                    'scheduledAt' => $entry['scheduledAt'], 'deduplicated' => $existing !== null];
            }
            $this->reconcile();
            $this->admit();
            // Recuperação contígua pode avançar, nunca saltar uma lacuna nem recuar o cursor.
            if ($advanceCursor || ($recoveryFrom !== null && ($cursor === null || ($recoveryFrom <= $cursor && $until >= $cursor)))) {
                $this->execute('UPDATE mammu_scheduler_scopes SET cursor_at=? WHERE scope=?', [$until->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s'), $this->config['scope']]);
            }
            foreach ($results as &$result) {
                $row = $this->row($result['occurrenceId']);
                $result['jobId'] = $row['job_id'];
                $result['state'] = $row['state'];
            }
            unset($result);
            return $results;
        });
        // Commit da origem ANTES da rede. Recibos outbox persistem além da retenção dos jobs.
        (new OutboxRelay($this->pdo, $this->target))->run($this->config['maxOccurrences']);
        $this->notify();
        return $results;
    }

    private function reconcile(): void {
        foreach ($this->scan(false) as $row) {
            $job = $this->target->job($row['job_id']);
            if ($job === null) {
                // Ainda não entregue, ou perda/prune prematuro: não liberar concorrência nem republicar.
                $delivered = $this->execute('SELECT delivered_at FROM mammu_queue_outbox WHERE id=?', [$row['job_id']])->fetchColumn();
                if ($delivered !== null && $delivered !== false) {
                    $this->update($row['id'], 'missing');
                }
                continue;
            }
            if ($row['cancel_requested']) {
                $this->target->cancel($row['job_id']);
            }
            $snapshot = array_intersect_key($job, array_flip(['state', 'attempt', 'max_attempts', 'timeout_seconds',
                'correlation_id', 'created_at', 'finished_at', 'attempts']));
            foreach ($snapshot['attempts'] as &$attempt) {
                if (!isset($attempt['execution_id'])) {
                    continue;
                } // tentativas Redis anteriores ao upgrade.
                $report = $this->execute(
                    'SELECT result,logs FROM mammu_scheduler_reports WHERE execution_id=? AND job_id=?',
                    [$attempt['execution_id'], $row['job_id']],
                )->fetch(PDO::FETCH_ASSOC);
                if ($report) {
                    $attempt['logs'] = json_decode($report['logs'], true, 64, JSON_THROW_ON_ERROR);
                    // Só uma tentativa aceita pela Queue pode fornecer resultado de sucesso.
                    if ($attempt['outcome'] === 'success') {
                        $attempt['result'] = json_decode($report['result'], true, 64, JSON_THROW_ON_ERROR);
                    }
                }
                $started = $attempt['started_at'];
                $start = is_numeric($started) ? (float) $started : (float) (new DateTimeImmutable($started, new DateTimeZone('UTC')))->format('U.u');
                $scheduled = (new DateTimeImmutable($row['scheduled_at'], new DateTimeZone('UTC')))->getTimestamp();
                $attempt['delay_ms'] = max(0, (int) (($start - $scheduled) * 1000));
            }
            unset($attempt);
            $this->execute(
                'UPDATE mammu_scheduler_occurrences SET state=?,snapshot=?,updated_at=UTC_TIMESTAMP(6) WHERE id=?',
                [$job['state'], json_encode($snapshot, JSON_THROW_ON_ERROR), $row['id']],
            );
        }
    }

    private function admit(): void {
        $active = $this->execute("SELECT task_id,category FROM mammu_scheduler_occurrences
            WHERE scope=? AND state IN ('queued','pending','reserved','missing')", [$this->config['scope']])->fetchAll(PDO::FETCH_ASSOC);
        $categories = array_count_values(array_column($active, 'category'));
        $tasks = array_count_values(array_column($active, 'task_id'));
        $total = count($active);
        // Publication validates each job against the consumer's registry, never an empty one.
        $outbox = new Outbox($this->jobs ?? new Registry());
        $admitted = 0;
        foreach ($this->scan(true) as $row) {
            if ($admitted >= $this->config['maxOccurrences']) {
                break;
            }
            if ($row['cancel_requested']) {
                $this->update($row['id'], 'cancelled');
                continue;
            }
            $entry = json_decode($row['definition'], true, 64, JSON_THROW_ON_ERROR);
            $ready = true;
            foreach ($entry['dependencies'] as $dependency) {
                $parent = $this->row($dependency);
                if ($parent && in_array($parent['state'], ['failed', 'cancelled'], true)) {
                    $this->update($row['id'], 'cancelled');
                    $ready = false;
                    break;
                }
                if (!$parent || $parent['state'] !== 'completed') {
                    $ready = false;
                }
            }
            $limit = $this->config['categoryConcurrency'][$row['category']] ?? 0;
            if (!$ready || ($this->config['concurrency'] && $total >= $this->config['concurrency'])
                || ($limit && ($categories[$row['category']] ?? 0) >= $limit)
                || ($entry['withoutOverlapping'] && ($tasks[$row['task_id']] ?? 0) > 0)) {
                continue;
            }
            $job = $outbox->append(
                $this->pdo,
                $entry['job'],
                $entry['payload'],
                $entry['jobVersion'],
                $entry['queue'],
                $entry['priority'],
                correlationId: $row['correlation_id'],
            );
            $this->execute(
                "UPDATE mammu_scheduler_occurrences SET state='queued',job_id=?,instance_id=?,updated_at=UTC_TIMESTAMP(6) WHERE id=?",
                [$job->jobId, $this->instanceId, $row['id']],
            );
            $categories[$row['category']] = ($categories[$row['category']] ?? 0) + 1;
            $tasks[$row['task_id']] = ($tasks[$row['task_id']] ?? 0) + 1;
            $total++;
            $admitted++;
        }
    }

    /** Keyset evita que um prefixo bloqueado impeça outras categorias e evita saltos ao mudar estados. */
    private function scan(bool $waiting): Generator {
        $last = null;
        do {
            $params = [$this->config['scope']];
            $states = $waiting ? "state='waiting'" : "state IN ('queued','pending','reserved','missing')";
            $where = '';
            if ($last !== null) {
                if ($waiting) {
                    $where = ' AND (scheduled_at>? OR (scheduled_at=? AND priority<?) OR (scheduled_at=? AND priority=? AND id>?))';
                    array_push($params, $last['scheduled_at'], $last['scheduled_at'], $last['priority'], $last['scheduled_at'], $last['priority'], $last['id']);
                } else {
                    $where = ' AND id>?';
                    $params[] = $last['id'];
                }
            }
            $order = $waiting ? 'scheduled_at,priority DESC,id' : 'id';
            $rows = $this->execute("SELECT * FROM mammu_scheduler_occurrences WHERE scope=? AND {$states}{$where}
                ORDER BY {$order} LIMIT " . $this->config['maxOccurrences'], $params)->fetchAll(PDO::FETCH_ASSOC);
            foreach ($rows as $row) {
                $last = $row;
                yield $row;
            }
        } while (count($rows) === $this->config['maxOccurrences']);
    }

    /** @return array<string, mixed>|null */
    public function occurrence(string $id): ?array {
        $row = $this->row($id);
        if ($row === null) {
            return null;
        }
        // Leitor seguro: payload/definição não são retornados.
        unset($row['definition']);
        $row['snapshot'] = $row['snapshot'] === null ? null : json_decode($row['snapshot'], true, 64, JSON_THROW_ON_ERROR);
        $row['actions'] = $this->execute('SELECT action,actor,reason,created_at FROM mammu_scheduler_actions WHERE occurrence_id=? ORDER BY created_at,id LIMIT 100', [$id])->fetchAll(PDO::FETCH_ASSOC);
        return $this->publicFields($row);
    }

    /** @param array<string|int, mixed> $data
     * @return array<string, mixed> */
    private function publicFields(array $data): array {
        $public = [];
        foreach ($data as $key => $value) {
            $name = is_string($key) ? preg_replace_callback('/_([a-z])/', static fn ($match) => strtoupper($match[1]), $key) : $key;
            $public[$name] = is_array($value) && !in_array($key, ['result', 'logs'], true) ? $this->publicFields($value) : $value;
        }
        return $public;
    }

    /** @return array<string, mixed> */
    public function metrics(): array {
        $states = $this->execute('SELECT state,COUNT(*) FROM mammu_scheduler_occurrences WHERE scope=? GROUP BY state', [$this->config['scope']])->fetchAll(PDO::FETCH_KEY_PAIR);
        $scope = $this->execute('SELECT cursor_at,instance_id,heartbeat_at FROM mammu_scheduler_scopes WHERE scope=?', [$this->config['scope']])->fetch(PDO::FETCH_ASSOC);
        return ['states' => array_map('intval', $states), 'scope' => $this->publicFields($scope ?: [])];
    }

    /** Redige conteúdo; identidades/tombstones, métricas, auditoria e recibos não expiram. */
    public function redact(int $days, int $limit = 1000): int {
        if ($days < 1 || $days > 36500 || $limit < 1 || $limit > 10000) {
            throw new InvalidArgumentException('Retenção inválida');
        }
        return $this->locked(function () use ($days, $limit): int {
            $rows = $this->execute(
                "SELECT id,job_id,snapshot FROM mammu_scheduler_occurrences WHERE scope=?
                AND state IN ('completed','failed','cancelled') AND updated_at<UTC_TIMESTAMP(6)-INTERVAL ? DAY
                AND JSON_CONTAINS_PATH(definition,'one','$.payload')=1 ORDER BY updated_at,id LIMIT {$limit}",
                [$this->config['scope'], $days],
            )->fetchAll(PDO::FETCH_ASSOC);
            foreach ($rows as $row) {
                $snapshot = $row['snapshot'] === null ? null : json_decode($row['snapshot'], true, 64, JSON_THROW_ON_ERROR);
                if ($snapshot !== null) {
                    foreach ($snapshot['attempts'] ?? [] as $index => $attempt) {
                        unset($snapshot['attempts'][$index]['result'], $snapshot['attempts'][$index]['logs']);
                    }
                }
                $this->execute(
                    "UPDATE mammu_scheduler_occurrences SET definition=JSON_REMOVE(definition,'$.payload'),snapshot=? WHERE id=?",
                    [$snapshot === null ? null : json_encode($snapshot, JSON_THROW_ON_ERROR), $row['id']],
                );
                $this->execute('DELETE FROM mammu_scheduler_reports WHERE job_id=?', [$row['job_id']]);
            }
            return count($rows);
        });
    }

    /** Relato explícito do handler; nenhuma captura de stdout, argumentos ou segredos de exceção. */
    /** @param array<string, mixed> $result
     * @param array<int, mixed> $logs */
    public function report(JobContext $context, array $result = [], array $logs = []): bool {
        $result = Payload::copy($result, 8192);
        if (!array_is_list($logs) || count($logs) > 32) {
            throw new InvalidArgumentException('Logs exigem até 32 linhas');
        }
        foreach ($logs as $line) {
            if (!is_string($line) || strlen($line) > 512) {
                throw new InvalidArgumentException('Linha de log exige até 512 bytes');
            }
        }
        $job = $this->target->job($context->jobId);
        if (!$job || $job['state'] !== 'reserved' || $this->target->executionId($job) !== $context->executionId
            || !$this->execute('SELECT 1 FROM mammu_scheduler_occurrences WHERE job_id=? AND scope=?', [$context->jobId, $this->config['scope']])->fetchColumn()) {
            return false;
        }
        // Append imutável. Corrida com lease expirada não pode promover relato a resultado aceito.
        return $this->execute(
            'INSERT IGNORE INTO mammu_scheduler_reports (execution_id,job_id,result,logs,created_at) VALUES (?,?,?,?,UTC_TIMESTAMP(6))',
            [$context->executionId, $context->jobId, json_encode($result, JSON_THROW_ON_ERROR), json_encode($logs, JSON_THROW_ON_ERROR)],
        )->rowCount() === 1;
    }

    public function cancel(string $id, string $actor, string $reason): bool {
        $this->authorize('cancel', $id, $actor, $reason);
        return $this->locked(function () use ($id, $actor, $reason): bool {
            $row = $this->row($id);
            if (!$row || in_array($row['state'], ['completed', 'failed', 'cancelled'], true)) {
                return false;
            }
            if ($row['cancel_requested']) {
                return true;
            }
            $this->execute(
                'INSERT INTO mammu_scheduler_actions (id,occurrence_id,action,actor,reason,created_at) VALUES (?,?,\'cancel\',?,?,UTC_TIMESTAMP(6))',
                [bin2hex(random_bytes(16)), $id, $actor, $reason],
            );
            $this->execute('UPDATE mammu_scheduler_occurrences SET cancel_requested=1,updated_at=UTC_TIMESTAMP(6) WHERE id=?', [$id]);
            if ($row['state'] === 'waiting') {
                $this->update($id, 'cancelled');
            }
            return true; // propagação durável no próximo tick; inclusive após entrega atrasada da outbox.
        });
    }

    public function authorize(string $kind, string $task, string $actor, string $reason): void {
        if ($actor === '' || strlen($actor) > 128 || $reason === '' || strlen($reason) > 512
            || preg_match('/[\x00-\x1f]/', $actor . $reason)) {
            throw new InvalidArgumentException('Ator/motivo inválidos');
        }
        if (!isset($this->config['authorizeTrigger']) || ($this->config['authorizeTrigger'])($kind, $task, $actor, $reason) !== true) {
            throw new LogicException('Operação Scheduler não autorizada');
        }
    }

    /** Notificação pelo menos uma vez: consumidor deduplica pelo occurrence id. */
    private function notify(): void {
        if (!isset($this->config['notify'])) {
            return;
        }
        $rows = $this->execute("SELECT id FROM mammu_scheduler_occurrences WHERE scope=? AND notified_at IS NULL
            AND state IN ('completed','failed','cancelled') ORDER BY updated_at,id LIMIT " . $this->config['maxOccurrences'], [$this->config['scope']])->fetchAll(PDO::FETCH_COLUMN);
        foreach ($rows as $id) {
            ($this->config['notify'])($this->occurrence($id));
            $this->execute('UPDATE mammu_scheduler_occurrences SET notified_at=UTC_TIMESTAMP(6) WHERE id=? AND scope=?', [$id, $this->config['scope']]);
        }
    }

    private function locked(Closure $operation): mixed {
        if ($this->pdo->inTransaction()) {
            throw new LogicException('Scheduler exige PDO dedicada sem transação externa');
        }
        $this->execute('INSERT IGNORE INTO mammu_scheduler_scopes (scope) VALUES (?)', [$this->config['scope']]);
        $this->pdo->beginTransaction();
        try {
            $scope = $this->execute('SELECT * FROM mammu_scheduler_scopes WHERE scope=? FOR UPDATE', [$this->config['scope']])->fetch(PDO::FETCH_ASSOC);
            $this->execute('UPDATE mammu_scheduler_scopes SET instance_id=?,heartbeat_at=UTC_TIMESTAMP(6) WHERE scope=?', [$this->instanceId, $this->config['scope']]);
            $result = $operation($scope);
            $this->pdo->commit();
            return $result;
        } catch (Throwable $error) {
            // @phpstan-ignore if.alwaysFalse
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $error;
        }
    }

    /** @return array<string, mixed>|null */
    private function row(string $id): ?array {
        if (!preg_match('/\A[a-f0-9]{64}\z/', $id)) {
            throw new InvalidArgumentException('ID de ocorrência inválido');
        }
        $row = $this->execute('SELECT * FROM mammu_scheduler_occurrences WHERE id=? AND scope=?', [$id, $this->config['scope']])->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    private function update(string $id, string $state): void {
        $this->execute('UPDATE mammu_scheduler_occurrences SET state=?,updated_at=UTC_TIMESTAMP(6) WHERE id=? AND scope=?', [$state, $id, $this->config['scope']]);
    }

    /** @param list<mixed> $params */
    private function execute(string $sql, array $params = []): PDOStatement {
        $statement = $this->pdo->prepare($sql);
        $statement->execute($params);
        return $statement;
    }
}
