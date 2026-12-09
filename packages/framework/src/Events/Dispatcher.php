<?php

declare(strict_types=1);

namespace Mammu\Events;

use LogicException;
use Mammu\Foundation\ConfigRepository;
use Mammu\Monitor\Monitor;
use Mammu\Queue\Config as QueueConfig;
use Mammu\Queue\Connection;
use Mammu\Queue\DispatchResult;
use Mammu\Queue\EnqueuedJob;
use Mammu\Queue\Outbox;
use Mammu\Queue\OutboxEntry;
use Mammu\Queue\Payload;
use Mammu\Queue\Queue;
use Mammu\Queue\Registry as JobRegistry;
use PDO;
use Throwable;

final class Dispatcher {
    private Queue $queue;
    private Outbox $outbox;
    private int $depth = 0;
    private bool $enabled;

    /**
     * @param array<string, mixed> $eventsConfig
     * @param array<string, mixed> $queueConfig
     */
    public function __construct(
        private readonly Registry $registry,
        JobRegistry $jobs,
        array $eventsConfig = ['enabled' => true],
        private readonly array $queueConfig = ['enabled' => true, 'driver' => 'sync'],
        ?Queue $queue = null,
        ?Outbox $outbox = null,
        private readonly ?Monitor $monitor = null,
    ) {
        $this->enabled = Config::enabledFromArray($eventsConfig);
        $registry->registerJobs($jobs, $this->enabled, $monitor);
        $this->queue = $queue ?? new Queue($jobs, $queueConfig);
        $this->outbox = $outbox ?? new Outbox($jobs, $queueConfig);
    }

    public static function fromRepository(
        Registry $registry,
        JobRegistry $jobs,
        ConfigRepository $repository,
        ?Queue $queue = null,
        ?Outbox $outbox = null,
        ?Monitor $monitor = null,
    ): self {
        $eventsConfig = $repository->get('settings.events', []);
        $queueConfig = QueueConfig::fromRepository($repository, false);

        return new self(
            $registry,
            $jobs,
            is_array($eventsConfig) ? $eventsConfig : [],
            $queueConfig,
            $queue,
            $outbox,
            $monitor,
        );
    }

    /**
     * Immediate dispatch; first failure interrupts fan-out, previous effects are not rolled back.
     *
     * @return array<string, DispatchResult|EnqueuedJob|null>
     */
    public function dispatch(object $event, ?Context $context = null): array {
        Config::check($this->enabled);
        if ($this->depth >= 32) {
            throw new LogicException('Nested events limit exceeded.');
        }

        [$definition, $listeners, $payload, $context] = $this->prepare($event, $context);
        $this->depth++;

        try {
            $results = [];
            foreach ($listeners as $listener) {
                if ($listener->async) {
                    $results[$listener->name . ':' . $listener->version] = $this->queue->dispatch(
                        $listener->jobName(),
                        $payload,
                        $listener->version,
                        $listener->queue,
                        $listener->priority,
                        correlationId: $context->correlationId,
                        parentExecutionId: $context->parentExecutionId,
                        originRequestId: $context->originRequestId,
                    );
                } else {
                    // Each listener receives its own reconstructed event, without shared mutation.
                    $listener->invoke($definition->decode($payload['data']), $context, $this->monitor);
                    $results[$listener->name . ':' . $listener->version] = null;
                }
            }

            return $results;
        } finally {
            $this->depth--;
        }
    }

    /**
     * Explicit call after commit; does not register callbacks or provide durability.
     *
     * @return array<string, DispatchResult|EnqueuedJob|null>
     */
    public function dispatchAfterCommit(PDO $source, object $event, ?Context $context = null): array {
        Config::check($this->enabled);
        if ($source->inTransaction()) {
            throw new LogicException('Commit before calling dispatchAfterCommit.');
        }

        return $this->dispatch($event, $context);
    }

    /**
     * All listeners become independent jobs, visible only after domain commit.
     *
     * @return array<string, OutboxEntry>
     */
    public function append(PDO $source, object $event, ?Context $context = null): array {
        Config::check($this->enabled);
        [, $listeners, $payload, $context] = $this->prepare($event, $context, true);
        if (!$source->inTransaction()) {
            throw new LogicException('Outbox events require an active transaction.');
        }

        Connection::check($source);
        $savepoint = 'mammu_events_' . bin2hex(random_bytes(8));
        $source->exec('SAVEPOINT ' . $savepoint);

        try {
            $entries = [];
            foreach ($listeners as $listener) {
                $entries[$listener->name . ':' . $listener->version] = $this->outbox->append(
                    $source,
                    $listener->jobName(),
                    $payload,
                    $listener->version,
                    $listener->queue,
                    $listener->priority,
                    correlationId: $context->correlationId,
                    parentExecutionId: $context->parentExecutionId,
                    originRequestId: $context->originRequestId,
                );
            }
            $source->exec('RELEASE SAVEPOINT ' . $savepoint);

            return $entries;
        } catch (Throwable $error) {
            // Rollback failure also propagates: caller must abort the transaction.
            $source->exec('ROLLBACK TO SAVEPOINT ' . $savepoint);
            $source->exec('RELEASE SAVEPOINT ' . $savepoint);
            throw $error;
        }
    }

    /**
     * @return array{0: Definition, 1: list<Listener>, 2: array<string, mixed>, 3: Context}
     */
    private function prepare(object $event, ?Context $context, bool $durable = false): array {
        $definition = $this->registry->forEvent($event);
        $listeners = $this->registry->listeners($definition);
        $context ??= new Context(
            parentExecutionId: $this->monitor?->executionId(),
            originRequestId: $this->monitor?->requestId(),
        );
        $payload = Payload::copy([
            'eventName' => $definition->name,
            'eventVersion' => $definition->version,
            'data' => $definition->encode($event),
            'context' => $context->envelope(),
        ], 65536);

        if ($durable || array_filter($listeners, static fn (Listener $listener): bool => $listener->async) !== []) {
            $config = QueueConfig::fromArray($this->queueConfig);
            if ($config['driver'] === 'sync') {
                throw new LogicException('Persistent listener requires mysql or redis Queue.');
            }
            /** @var int $maxBytes */
            $maxBytes = $config['maxPayloadBytes'];
            Payload::copy($payload, $maxBytes);
        }

        return [$definition, $listeners, $payload, $context];
    }
}
