<?php

declare(strict_types=1);

namespace Mammu\Queue;

use InvalidArgumentException;
use LogicException;
use Mammu\Database\ConnectionManager;
use Mammu\Foundation\ConfigRepository;
use Mammu\Runtime\Execution;
use Mammu\Runtime\RequestScope;
use Mammu\Runtime\ResettableInterface;
use Throwable;

/**
 * Explicit dispatch: immediate sync execution or operational MySQL/Redis enqueue.
 */
final class Queue {
    private Execution $execution;

    /** @var array<int, ResettableInterface> */
    private array $resettables = [];

    private bool $usable = true;
    private int $depth = 0;

    /**
     * @param array<string, mixed> $config
     * @param array<string, mixed> $dbConfigs
     */
    public function __construct(
        private readonly Registry $registry,
        private readonly array $config = ['enabled' => true, 'driver' => 'sync'],
        private readonly ?Store $store = null,
        private readonly ?ConnectionManager $connections = null,
        private readonly array $dbConfigs = [],
    ) {
        $this->execution = new Execution();
    }

    public static function fromRepository(
        Registry $registry,
        ConfigRepository $repository,
        ?Store $store = null,
        ?ConnectionManager $connections = null,
    ): self {
        $config = Config::fromRepository($repository, false);
        $dbConfigs = $repository->get('db', []);

        return new self(
            $registry,
            $config,
            $store,
            $connections,
            is_array($dbConfigs) ? $dbConfigs : [],
        );
    }

    public function registerResettable(ResettableInterface $service): void {
        $this->resettables[spl_object_id($service)] = $service;
    }

    /**
     * Atomic publication of up to 100 jobs into a single queue.
     *
     * @param array<int|string, mixed> $jobs
     */
    public function batch(array $jobs, string $queue = 'default', bool $failFast = false, bool $chain = false): string {
        $config = Config::fromArray($this->config);
        if ($config['driver'] === 'sync') {
            throw new LogicException('Groups require a durable driver.');
        }

        Config::queueName($queue);
        if ($jobs === [] || count($jobs) > 100 || !array_is_list($jobs)) {
            throw new InvalidArgumentException('Group requires a list of 1 to 100 jobs.');
        }

        $entries = [];
        foreach ($jobs as $job) {
            if (!is_array($job) || !is_string($job['name'] ?? null) || !is_array($job['payload'] ?? null)) {
                throw new InvalidArgumentException('Group job requires name and payload.');
            }
            $version = $job['version'] ?? 1;
            if (!is_int($version)) {
                throw new InvalidArgumentException('Invalid job version.');
            }

            /** @var int $maxBytes */
            $maxBytes = $config['maxPayloadBytes'];
            $payload = Payload::copy($job['payload'], $maxBytes);
            $this->registry->get($job['name'], $version)->validate($payload);
            $entries[] = [
                'context' => new JobContext($job['name'], $version, $queue, 0),
                'payload' => $payload,
                'config' => $config,
            ];
        }

        $id = bin2hex(random_bytes(16));
        $this->resolveStore($config)->enqueueGroup($id, $entries, $chain, $failFast || $chain);

        return $id;
    }

    /**
     * @param array<int|string, mixed> $jobs
     */
    public function chain(array $jobs, string $queue = 'default'): string {
        return $this->batch($jobs, $queue, true, true);
    }

    /**
     * @param array<string, mixed> $payload
     */
    public function dispatch(
        string $name,
        array $payload,
        int $version = 1,
        string $queue = 'default',
        int $priority = 0,
        int $delaySeconds = 0,
        ?string $correlationId = null,
        ?string $parentExecutionId = null,
        ?string $originRequestId = null,
        ?string $deduplicationKey = null,
    ): DispatchResult|EnqueuedJob {
        // Disabled: does not consult driver, registry, payload, connections, or callbacks.
        $config = Config::fromArray($this->config);

        /** @var int $maxBytes */
        $maxBytes = $config['maxPayloadBytes'];
        if ($deduplicationKey !== null && (strlen($deduplicationKey) < 1 || strlen($deduplicationKey) > 191)) {
            throw new InvalidArgumentException('Deduplication key must be 1 to 191 bytes.');
        }
        if (
            preg_match('/\A[a-z][a-z0-9._-]{0,63}\z/', $queue) !== 1
            || $priority < -32768
            || $priority > 32767
            || $delaySeconds < 0
        ) {
            throw new InvalidArgumentException('Invalid queue, priority, or delay.');
        }
        if ($config['driver'] === 'sync' && ($delaySeconds !== 0 || $deduplicationKey !== null)) {
            throw new LogicException('Sync driver does not support delay or deduplication; use mysql or redis.');
        }
        if (!$this->usable) {
            throw new LogicException('Queue is invalid after lifecycle failure; retire the worker.');
        }
        if ($this->depth >= 32) {
            throw new LogicException('Nested sync dispatch limit exceeded.');
        }

        $job = $this->registry->get($name, $version);
        $payload = Payload::copy($payload, $maxBytes);
        $context = new JobContext($name, $version, $queue, $priority, $correlationId, $parentExecutionId, $originRequestId);

        if ($config['driver'] !== 'sync') {
            if ($delaySeconds > 31536000) {
                throw new InvalidArgumentException('Maximum delay is one year.');
            }
            // Pure consumer validation before persisting; repeated in subprocess.
            $job->validate($payload);

            return $this->resolveStore($config)->enqueue($context, $payload, $config, $delaySeconds, $deduplicationKey);
        }

        $outer = Execution::current();
        if ($outer === null && RequestScope::active()) {
            throw new LogicException('RequestScope active without Execution; execute job after closing the scope.');
        }
        if ($outer === null && $this->connections !== null && $this->connections->hasOpenTransaction()) {
            throw new LogicException('Active external transaction; use Queue inside a Runtime Execution boundary.');
        }

        $execution = $outer ?? $this->execution;
        foreach ($this->resettables as $service) {
            if ($outer !== null) {
                $outer->registerScopedResettable($service);
            } else {
                $execution->registerResettable($service);
            }
        }

        /** @var ?Throwable $handlerFailure */
        $handlerFailure = null;
        $handle = static function () use ($job, $payload, $context, &$handlerFailure): DispatchResult {
            try {
                $job->validate($payload);

                return new DispatchResult($context, $job->handle($payload, $context));
            } catch (Throwable $e) {
                $handlerFailure = $e;
                throw $e;
            }
        };

        $this->depth++;
        try {
            return $outer !== null ? $handle() : $execution->run($handle);
        } catch (Throwable $e) {
            if ($outer === null && $e !== $handlerFailure) {
                $this->usable = false;
            }
            throw $e;
        } finally {
            $this->depth--;
        }
    }

    /**
     * @param array<string, mixed> $config
     */
    private function resolveStore(array $config): Store {
        return $this->store ?? Stores::open($config, $this->dbConfigs);
    }
}
