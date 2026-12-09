<?php

declare(strict_types=1);

namespace Mammu\Scheduler;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use LogicException;
use Mammu\Queue\Config as QueueConfig;
use Mammu\Queue\Payload;
use Mammu\Queue\Registry as JobRegistry;
use OverflowException;

/** Planeja uma janela (from, until]; Queue é o único executor. Ocorrências persistidas e entrega pela outbox. */
final class Scheduler {
    private Closure $clock;

    /** @param array<string, mixed> $config
     * @param array<string, mixed> $queueConfig
     * @param array<string, mixed> $dbConfigs */
    public function __construct(?Closure $clock = null, private readonly array $config = ['enabled' => true], private readonly array $queueConfig = ['enabled' => true, 'driver' => 'mysql'], private readonly ?JobRegistry $jobRegistry = null, private readonly array $dbConfigs = []) {
        $this->clock = $clock ?? static fn () => new DateTimeImmutable('now', new DateTimeZone('UTC'));
    }

    public function now(): DateTimeImmutable {
        $now = ($this->clock)();
        if (!$now instanceof DateTimeImmutable) {
            throw new LogicException('Relógio deve retornar DateTimeImmutable');
        }
        return Schedule::at($now->getTimestamp());
    }

    /** @return list<array<string, mixed>> */
    public function describe(): array {
        $config = Config::fromArray($this->config);
        $registry = Config::registry($config);
        $overrides = Config::overrides($config, $registry);
        $now = $this->now();
        return array_map(static function (Task $task) use ($overrides, $now): array {
            $override = $overrides[$task->id] ?? new Override();
            return ['id' => $task->id, 'version' => $task->version, 'job' => $task->job, 'jobVersion' => $task->jobVersion,
                'calendar' => get_object_vars($task->schedule), 'category' => $task->category, 'tags' => $task->tags,
                'priority' => $override->priority ?? $task->priority, 'active' => $override->active($task, $now),
                'missed' => $task->missed, 'nextAt' => $task->schedule->next($now)?->format(DATE_ATOM)];
        }, $registry->all());
    }

    /** @return list<array<string, mixed>> */
    public function plan(?DateTimeImmutable $from = null, ?DateTimeImmutable $until = null): array {
        $config = Config::fromArray($this->config);
        $until ??= $this->now();
        $from ??= Schedule::at($until->getTimestamp() - $config['lookbackSeconds']);
        if ($until->format('u') !== '000000' || $from->format('u') !== '000000' || $from > $until
            || $until->getTimestamp() - $from->getTimestamp() > 31536000) {
            throw new InvalidArgumentException('Janela exige segundos inteiros, from <= until e no máximo um ano');
        }
        if ($until > $this->now()) {
            throw new InvalidArgumentException('Janela futura não pode ser despachada');
        }
        $registry = Config::registry($config);
        $overrides = Config::overrides($config, $registry);
        $entries = [];
        foreach ($registry->all() as $task) {
            $override = $overrides[$task->id] ?? new Override();
            if (!$override->active($task, $until)) {
                continue;
            }
            // Pausa com retomada programada descarta ocorrências anteriores ao instante de retomada.
            $start = $from;
            if ($override->paused && $override->resumeAt !== null && $override->resumeAt > $from) {
                $start = Schedule::at($override->resumeAt->getTimestamp() - 1);
            }
            if ($task->missed === 'catchUp') {
                $at = $task->schedule->next($start);
                while ($at !== null && $at <= $until) {
                    $entries[] = $this->entry($task, $override, $config['scope'], $at, $registry);
                    if (count($entries) > $config['maxOccurrences']) {
                        throw new OverflowException('Limite de ocorrências; reduza a janela antes de publicar');
                    }
                    $next = $task->schedule->next($at);
                    if ($next !== null && $next <= $at) {
                        throw new LogicException('Calendário não avançou');
                    }
                    $at = $next;
                }
            } else {
                $at = $task->schedule->previous($until);
                if ($at !== null && $at > $start && ($task->missed !== 'skip' || $until->getTimestamp() - $at->getTimestamp() < 60)) {
                    $entries[] = $this->entry($task, $override, $config['scope'], $at, $registry);
                }
            }
            if (count($entries) > $config['maxOccurrences']) {
                throw new OverflowException('Limite de ocorrências; reduza a janela antes de publicar');
            }
        }
        usort($entries, static fn (array $a, array $b): int => [$a['scheduledAt'], -$a['priority'], $a['taskId']] <=> [$b['scheduledAt'], -$b['priority'], $b['taskId']]);
        return $entries;
    }

    /** Cursor e ocorrências persistem juntos; recuperação contígua avança sem saltar lacunas. */
    /** @return array<int, array<string, mixed>> */
    public function run(?DateTimeImmutable $from = null, ?DateTimeImmutable $until = null): array {
        Config::fromArray($this->config);
        if (PHP_SAPI !== 'cli') {
            throw new LogicException('Scheduler executa somente em CLI');
        }
        $queueConfig = QueueConfig::fromArray($this->queueConfig);
        if ($queueConfig['driver'] === 'sync') {
            throw new LogicException('Scheduler exige Queue durável mysql ou redis; sync não é permitido');
        }
        $until ??= $this->now();
        $history = History::open($this->config, $this->queueConfig, $this->dbConfigs, $this->jobRegistry);
        return $history->tick(function (?DateTimeImmutable $cursor) use ($from, $until, $queueConfig): array {
            $entries = $this->plan($from ?? $cursor, $until);
            $this->validate($entries, $queueConfig);
            if ($from !== null) {
                foreach ($entries as &$entry) {
                    $entry['trigger'] = 'recovery';
                }
                unset($entry);
            }
            return $entries;
        }, $until, $from === null, $from);
    }

    /** Entrada confiável: callback do consumidor autoriza ator, motivo e tipo de trigger. */
    /** @return array<int, array<string, mixed>> */
    public function trigger(string $taskId, string $requestId, string $kind, string $actor, string $reason, ?string $parentId = null): array {
        $config = Config::fromArray($this->config);
        if (PHP_SAPI !== 'cli') {
            throw new LogicException('Triggers executam somente em CLI');
        }
        $queueConfig = QueueConfig::fromArray($this->queueConfig);
        if ($queueConfig['driver'] === 'sync') {
            throw new LogicException('Scheduler exige Queue durável');
        }
        if (!in_array($kind, ['manual', 'retry', 'dependency', 'external'], true)
            || !preg_match('/\A[A-Za-z0-9_-]{1,128}\z/', $requestId)) {
            throw new InvalidArgumentException('Trigger/requestId inválido');
        }
        $registry = Config::registry($config);
        $registry->all(); // valida o grafo completo antes de qualquer publicação.
        $task = $registry->get($taskId);
        $overrides = Config::overrides($config, $registry);
        $now = $this->now();
        $override = $overrides[$taskId] ?? new Override();
        if (!$override->active($task, $now)) {
            throw new LogicException('Tarefa pausada/desativada');
        }
        $history = History::open($this->config, $this->queueConfig, $this->dbConfigs, $this->jobRegistry);
        $history->authorize($kind, $taskId, $actor, $reason);
        if (in_array($kind, ['retry', 'dependency'], true)) {
            $parent = $parentId === null ? null : $history->occurrence($parentId);
            if (!$parent || ($kind === 'retry' && ($parent['taskId'] !== $taskId || !in_array($parent['state'], ['failed', 'cancelled'], true)))
                || ($kind === 'dependency' && $parent['state'] !== 'completed')) {
                throw new LogicException('Ocorrência precedente incompatível com trigger');
            }
        } elseif ($parentId !== null) {
            throw new InvalidArgumentException('Parent somente em retry/dependency');
        }
        if ($kind === 'dependency' && !in_array($parent['taskId'], $task->dependencies, true)) {
            throw new LogicException('Trigger de dependência exige predecessor declarado');
        }
        $at = isset($parent) ? new DateTimeImmutable($parent['scheduledAt'], new DateTimeZone('UTC')) : $now;
        $entry = $this->entry($task, $override, $config['scope'], $at, $registry);
        if ($kind === 'dependency') {
            $entry['dependencies'] = [$parentId];
        }
        $entry['occurrenceId'] = hash('sha256', json_encode([$config['scope'], $taskId, $task->version, $kind, $requestId], JSON_THROW_ON_ERROR));
        $entry += ['trigger' => $kind, 'actor' => $actor, 'reason' => $reason, 'parentId' => $parentId];
        $this->validate([$entry], $queueConfig);
        return $history->tick(fn () => [$entry], $now, false);
    }

    /** @param list<array<string, mixed>> $entries
     * @param array<string, mixed> $queueConfig */
    private function validate(array $entries, array $queueConfig): void {
        $registry = ($this->jobRegistry ?? new JobRegistry());
        foreach ($entries as $entry) {
            Payload::copy($entry['payload'], $queueConfig['maxPayloadBytes']);
            $registry->get($entry['job'], $entry['jobVersion'])->validate($entry['payload']);
        }
    }

    /** @return array<string, mixed> */
    private function entry(Task $task, Override $override, string $scope, DateTimeImmutable $at, Registry $registry): array {
        return ['taskId' => $task->id, 'taskVersion' => $task->version, 'scope' => $scope,
            'occurrenceId' => $task->occurrenceId($scope, $at), 'scheduledAt' => $at->format('Y-m-d\TH:i:s\Z'),
            'job' => $task->job, 'jobVersion' => $task->jobVersion, 'payload' => $task->payload,
            'queue' => $task->queue, 'priority' => $override->priority ?? $task->priority,
            'category' => $task->category, 'withoutOverlapping' => $task->withoutOverlapping,
            'dependencies' => array_map(static function (string $id) use ($scope, $at, $registry): string {
                return $registry->get($id)->occurrenceId($scope, $at);
            }, $task->dependencies)];
    }
}
