<?php

declare(strict_types=1);

namespace Mammu\Operations;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use Mammu\Events\Observer as EventObserver;
use Mammu\Events\Registry as EventRegistry;
use Mammu\Queue\Observer as QueueObserver;
use Mammu\Scheduler\Observer as SchedulerObserver;
use Mammu\Scheduler\Scheduler;
use OutOfBoundsException;
use PDO;
use PDOException;
use Throwable;

/**
 * Transport-agnostic read API for the operational state of Queue, Scheduler and Events: backlog, worker liveness,
 * per-job performance, task cadence, event delivery and prioritized health alerts.
 *
 * Like `MonitorApi` it registers no routes and checks no permission: the application exposes it behind its own
 * authentication and authorization. Every endpoint returns `[message, data, httpStatus]`, never throws, never returns
 * payloads and never leaks driver messages. `['installed' => false]` (HTTP 200) means a Mammu schema is not in the
 * database yet, which is a setup state rather than an error.
 *
 * Endpoints: health, queues, jobs, job, stats, throughput, workers, schedule, scheduleRuns, events, eventDeliveries,
 * eventTrace, outbox. Applications add their own facts (for example notification ledgers) with `addSection()` and
 * `addCheck()`.
 */
final class ObservabilityApi {
    public const ENDPOINTS = [
        'health', 'queues', 'jobs', 'job', 'stats', 'throughput', 'workers', 'schedule', 'scheduleRuns',
        'events', 'eventDeliveries', 'eventTrace', 'outbox',
    ];

    private const DEFAULT_WINDOW = '-24 hours';
    private const DEFAULT_LIMIT = 50;
    private const MAX_LIMIT = 200;

    /** @var array<string, Closure(): mixed> */
    private array $sections = [];

    /** @var list<Closure(): list<array<string, mixed>>> */
    private array $checks = [];

    private ?PDO $pdo = null;

    /**
     * @param Closure(): PDO $connection operational connection (queue and scheduler share a database)
     * @param array<string, mixed> $schedulerConfig `settings.scheduler`, including its `registry`
     */
    public function __construct(
        private readonly Closure $connection,
        private readonly array $schedulerConfig = [],
        private readonly ?EventRegistry $events = null,
        private readonly bool $queueEnabled = true,
    ) {
    }

    /** Adds a named block to the `queues` overview (e.g. a notification ledger summary). */
    public function addSection(string $name, Closure $read): void {
        $this->sections[$name] = $read;
    }

    /**
     * Adds alerts to `health`. The closure returns a list of `alert()` results.
     *
     * @param Closure(): list<array<string, mixed>> $check
     */
    public function addCheck(Closure $check): void {
        $this->checks[] = $check;
    }

    /**
     * @param array<string, mixed> $context machine-readable facts the UI formats in its own language
     * @return array{level: string, code: string, message: string, context: array<string, mixed>}
     */
    public static function alert(string $level, string $code, string $message, array $context = []): array {
        return ['level' => $level, 'code' => $code, 'message' => $message, 'context' => $context];
    }

    /**
     * @param array<string, mixed> $params query-string parameters (any type; validated here)
     * @return array{0: string, 1: mixed, 2: int}
     */
    public function handle(string $endpoint, array $params = []): array {
        if (!in_array($endpoint, self::ENDPOINTS, true)) {
            return ['Unknown endpoint', [], 404];
        }

        try {
            return ['', $this->dispatch($endpoint, $params), 200];
        } catch (OutOfBoundsException $e) {
            return [$e->getMessage(), [], 404];
        } catch (InvalidArgumentException $e) {
            return [$e->getMessage(), [], 422];
        } catch (PDOException $e) {
            // 42S02: a Mammu table is missing, so the module is not installed in this database.
            if ($e->getCode() === '42S02') {
                return ['', ['installed' => false], 200];
            }

            error_log('[Mammu][observability] ObservabilityApi failed with ' . $e::class . ' ' . $e->getCode());

            return ['Error querying operational state', [], 500];
        } catch (Throwable $e) {
            // The message may carry a DSN or credentials: only the class is logged.
            error_log('[Mammu][observability] ObservabilityApi failed with ' . $e::class);

            return ['Error querying operational state', [], 500];
        }
    }

    /**
     * @param array<string, mixed> $params
     */
    private function dispatch(string $endpoint, array $params): mixed {
        return match ($endpoint) {
            'health' => $this->health(),
            'queues' => $this->overview(),
            'jobs' => ['items' => $this->queue()->jobs(
                $this->text($params['state'] ?? null),
                $this->text($params['queue'] ?? null),
                $this->text($params['name'] ?? null),
                $this->limit($params['limit'] ?? null),
                filter_var($params['stuck'] ?? false, FILTER_VALIDATE_BOOLEAN),
            )],
            'job' => $this->queue()->job((string) ($params['id'] ?? ''))
                ?? throw new OutOfBoundsException('Job not found (or already pruned)'),
            'stats' => ['items' => $this->queue()->stats(...[...$this->range($params), $this->limit($params['limit'] ?? null)])],
            'throughput' => ['items' => $this->queue()->throughput(...[...$this->range($params), $this->text($params['queue'] ?? null)])],
            'workers' => ['items' => $this->queue()->workers($this->limit($params['limit'] ?? null))],
            'schedule' => $this->schedule(),
            'scheduleRuns' => ['items' => $this->scheduler()->occurrences(
                $this->text($params['task'] ?? null),
                $this->text($params['state'] ?? null),
                $this->limit($params['limit'] ?? null),
            )],
            'events' => $this->events($params),
            'eventDeliveries' => ['items' => $this->eventObserver()->deliveries(
                $this->text($params['state'] ?? null),
                $this->text($params['listener'] ?? null),
                $this->limit($params['limit'] ?? null),
            )],
            'eventTrace' => ['items' => $this->eventObserver()->trace((string) ($params['id'] ?? ''))],
            'outbox' => $this->eventObserver()->outbox(),
            default => throw new OutOfBoundsException('Unknown endpoint'),
        };
    }

    /** @return array<string, mixed> */
    private function overview(): array {
        $overview = [
            'queues' => $this->queue()->queues(),
            'scheduler' => $this->optional(fn (): array => $this->scheduler()->scheduler()),
            'config' => [
                'queueEnabled' => $this->queueEnabled,
                'schedulerEnabled' => ($this->schedulerConfig['enabled'] ?? false) === true,
            ],
        ];

        foreach ($this->sections as $name => $read) {
            $overview[$name] = $read();
        }

        return $overview;
    }

    /** @return array{status: string, alerts: list<array<string, mixed>>} */
    private function health(): array {
        $alerts = [];

        foreach ($this->queue()->queues() as $queue) {
            $name = $queue['queue'];

            if ($queue['health'] === 'stalled') {
                $alerts[] = self::alert('critical', 'queue.stalled', "Queue \"$name\" is stalled: "
                    . "{$queue['readyBacklog']} ready job(s) and no live worker", [
                        'queue' => $name,
                        'readyBacklog' => $queue['readyBacklog'],
                        'lastHeartbeat' => $queue['lastHeartbeat'],
                    ]);
            } elseif ($queue['health'] === 'degraded') {
                $alerts[] = self::alert('warning', 'queue.backlog', "Queue \"$name\" is late: the oldest ready job has "
                    . "waited {$queue['oldestReadyWaitSeconds']}s", [
                        'queue' => $name,
                        'oldestReadyWaitSeconds' => $queue['oldestReadyWaitSeconds'],
                    ]);
            }

            if ($queue['expiredReservations'] > 0) {
                $alerts[] = self::alert('warning', 'queue.leaseExpired', "Queue \"$name\": "
                    . "{$queue['expiredReservations']} job(s) with an expired lease (a worker died mid-job)", [
                        'queue' => $name,
                        'count' => $queue['expiredReservations'],
                    ]);
            }

            $failures = $queue['lastHour']['failed'] + $queue['lastHour']['abandoned'];

            if ($failures > 0) {
                $alerts[] = self::alert('warning', 'queue.failures', "Queue \"$name\": $failures failed attempt(s) "
                    . 'in the last hour', ['queue' => $name, 'count' => $failures]);
            }
        }

        if (($this->schedulerConfig['enabled'] ?? false) === true) {
            $alerts = [...$alerts, ...$this->schedulerAlerts()];
        }

        foreach ($this->checks as $check) {
            $alerts = [...$alerts, ...$check()];
        }

        $alerts = [...array_filter($alerts, static fn (array $a): bool => $a['level'] === 'critical'),
            ...array_filter($alerts, static fn (array $a): bool => $a['level'] !== 'critical')];

        return [
            'status' => $alerts === [] ? 'ok' : ($alerts[0]['level'] === 'critical' ? 'critical' : 'warning'),
            'alerts' => $alerts,
        ];
    }

    /** @return list<array<string, mixed>> */
    private function schedulerAlerts(): array {
        $alerts = [];
        $scheduler = $this->scheduler();
        $state = $scheduler->scheduler();

        if (!$state['alive']) {
            $alerts[] = self::alert('critical', 'scheduler.down', 'The scheduler process (scheduler:work) has no heartbeat: '
                . 'no periodic task is being fired', ['heartbeatAt' => $state['heartbeatAt']]);
        }

        foreach ($scheduler->tasks($this->describeTasks()) as $task) {
            if ($task['late']) {
                $alerts[] = self::alert('warning', 'schedule.late', "Task \"{$task['id']}\" is late: last run was scheduled "
                    . "at {$task['lastScheduledAt']} UTC", ['task' => $task['id'], 'lastScheduledAt' => $task['lastScheduledAt']]);
            } elseif ($task['active'] && in_array($task['lastState'], ['failed', 'missing'], true)) {
                $alerts[] = self::alert('warning', 'schedule.failed', "Task \"{$task['id']}\" ended as "
                    . "\"{$task['lastState']}\" on its last run", ['task' => $task['id'], 'state' => $task['lastState']]);
            }
        }

        return $alerts;
    }

    /** @return array<string, mixed> */
    private function schedule(): array {
        $enabled = ($this->schedulerConfig['enabled'] ?? false) === true;

        try {
            return [
                'installed' => true,
                'enabled' => $enabled,
                'scheduler' => $this->scheduler()->scheduler(),
                'tasks' => $this->scheduler()->tasks($this->describeTasks()),
            ];
        } catch (PDOException $e) {
            if ($e->getCode() !== '42S02') {
                throw $e;
            }

            // The registered tasks are still worth showing before the schema exists: they are the plan.
            return ['installed' => false, 'enabled' => $enabled, 'scheduler' => null,
                'tasks' => array_map(static fn (array $task): array => [
                    'id' => $task['id'], 'job' => $task['job'], 'category' => $task['category'],
                    'active' => $task['active'], 'calendar' => $task['calendar'], 'nextAt' => $task['nextAt'],
                ], $this->describeTasks())];
        }
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    private function events(array $params): array {
        [$from, $to] = $this->range($params);

        return [
            'registered' => $this->events !== null,
            'events' => $this->events === null ? [] : $this->eventObserver()->catalog($from, $to),
        ];
    }

    /**
     * @param callable(): array<mixed> $read
     * @return array<mixed>
     */
    private function optional(callable $read): array {
        try {
            return $read();
        } catch (PDOException $e) {
            if ($e->getCode() !== '42S02') {
                throw $e;
            }

            return ['installed' => false];
        }
    }

    /** @return list<array<string, mixed>> */
    private function describeTasks(): array {
        if (!isset($this->schedulerConfig['registry'])) {
            return [];
        }

        // Describing the registry is read-only, so it works while the scheduler process is switched off.
        return (new Scheduler(config: ['enabled' => true] + $this->schedulerConfig))->describe();
    }

    private function queue(): QueueObserver {
        return new QueueObserver($this->pdo());
    }

    private function scheduler(): SchedulerObserver {
        return new SchedulerObserver($this->pdo(), (string) ($this->schedulerConfig['scope'] ?? 'default'));
    }

    private function eventObserver(): EventObserver {
        return new EventObserver($this->pdo(), $this->events ?? new EventRegistry());
    }

    private function pdo(): PDO {
        return $this->pdo ??= ($this->connection)();
    }

    /**
     * @param array<string, mixed> $params
     * @return array{0: DateTimeImmutable, 1: DateTimeImmutable}
     */
    private function range(array $params): array {
        $utc = new DateTimeZone('UTC');
        $to = $this->date($params['to'] ?? null, $utc) ?? new DateTimeImmutable('now', $utc);
        $from = $this->date($params['from'] ?? null, $utc) ?? $to->modify(self::DEFAULT_WINDOW);

        if ($from >= $to) {
            throw new InvalidArgumentException('Invalid range: from must be before to');
        }

        return [$from, $to];
    }

    private function date(mixed $value, DateTimeZone $utc): ?DateTimeImmutable {
        if (!is_string($value) || $value === '') {
            return null;
        }

        try {
            return (new DateTimeImmutable($value, $utc))->setTimezone($utc);
        } catch (Throwable) {
            throw new InvalidArgumentException('Invalid date');
        }
    }

    private function text(mixed $value): ?string {
        return is_string($value) && $value !== '' && mb_strlen($value) <= 191 ? $value : null;
    }

    private function limit(mixed $value): int {
        if (!is_scalar($value) || preg_match('/^\d+$/D', (string) $value) !== 1) {
            return self::DEFAULT_LIMIT;
        }

        return max(1, min((int) $value, self::MAX_LIMIT));
    }
}
