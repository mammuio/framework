<?php

declare(strict_types=1);

namespace Mammu\Events;

use InvalidArgumentException;
use LogicException;
use Mammu\Monitor\Monitor;
use Mammu\Queue\Job;
use Mammu\Queue\JobContext;
use Mammu\Queue\Registry as JobRegistry;

/**
 * Registry sealed when building the dispatcher: deterministic fan-out snapshot.
 */
final class Registry {
    /** @var array<string, Definition> */
    private array $definitions = [];

    /** @var array<string, Definition> */
    private array $classes = [];

    /** @var array<string, Listener> */
    private array $listeners = [];

    private bool $sealed = false;

    public function register(Definition $definition): void {
        $this->mutable();
        $key = $definition->name . ':' . $definition->version;
        if (isset($this->definitions[$key]) || isset($this->classes[$definition->eventClass])) {
            throw new InvalidArgumentException('Event name/version/class already registered.');
        }
        $this->definitions[$key] = $definition;
        $this->classes[$definition->eventClass] = $definition;
    }

    public function listen(Listener $listener): void {
        $this->mutable();
        $this->definition($listener->eventName, $listener->eventVersion);
        $key = $listener->jobName() . ':' . $listener->version;
        if (isset($this->listeners[$key])) {
            throw new InvalidArgumentException('Listener/version already registered.');
        }
        $this->listeners[$key] = $listener;
    }

    public function seal(): void {
        $this->sealed = true;
    }

    public function definition(string $name, int $version): Definition {
        return $this->definitions[$name . ':' . $version]
            ?? throw new InvalidArgumentException('Event/version not registered.');
    }

    public function forEvent(object $event): Definition {
        return $this->classes[$event::class]
            ?? throw new InvalidArgumentException('Event type not registered.');
    }

    /**
     * @return list<Listener>
     */
    public function listeners(Definition $event): array {
        $listeners = array_values(array_filter(
            $this->listeners,
            static fn (Listener $listener): bool => $listener->eventName === $event->name
                && $listener->eventVersion === $event->version,
        ));
        // usort is stable since PHP 8: ties preserve registration order.
        usort($listeners, static fn (Listener $a, Listener $b): int => $b->priority <=> $a->priority);

        return $listeners;
    }

    /**
     * Catalog for observability: every event version with its listeners, without closures or payload shapes.
     *
     * @return list<array{name: string, version: int, class: class-string, listeners: list<array<string, mixed>>}>
     */
    public function describe(): array {
        $out = [];

        foreach ($this->definitions as $definition) {
            $out[] = [
                'name' => $definition->name,
                'version' => $definition->version,
                'class' => $definition->eventClass,
                'listeners' => array_map(static fn (Listener $listener): array => [
                    'name' => $listener->name,
                    'job' => $listener->jobName(),
                    'version' => $listener->version,
                    'async' => $listener->async,
                    'queue' => $listener->queue,
                    'priority' => $listener->priority,
                ], $this->listeners($definition)),
            ];
        }

        return $out;
    }

    /**
     * Also called by the worker bootstrap, using the same Queue registry as other jobs.
     */
    public function registerJobs(JobRegistry $jobs, bool $enabled = true, ?Monitor $monitor = null): void {
        $this->seal();
        foreach ($this->listeners as $listener) {
            $definition = $this->definition($listener->eventName, $listener->eventVersion);
            $decode = static function (array $payload, ?JobContext $job = null) use ($definition): array {
                if (
                    !self::keys($payload, ['eventName', 'eventVersion', 'data', 'context'])
                    || $payload['eventName'] !== $definition->name
                    || $payload['eventVersion'] !== $definition->version
                    || !is_array($payload['data'])
                    || !is_array($payload['context'])
                    || !self::keys($payload['context'], ['eventId', 'correlationId', 'causationId', 'parentExecutionId', 'originRequestId'])
                ) {
                    throw new InvalidArgumentException('Invalid event envelope.');
                }

                foreach ($payload['context'] as $key => $value) {
                    if ((!in_array($key, ['eventId', 'correlationId'], true) && $value === null) || is_string($value)) {
                        continue;
                    }
                    throw new InvalidArgumentException('Invalid event context.');
                }

                $context = new Context(
                    eventId: $payload['context']['eventId'],
                    correlationId: $payload['context']['correlationId'],
                    causationId: $payload['context']['causationId'],
                    parentExecutionId: $payload['context']['parentExecutionId'],
                    originRequestId: $payload['context']['originRequestId'],
                    job: $job,
                );

                if (
                    $job !== null
                    && (
                        $job->correlationId !== $context->correlationId
                        || $job->parentExecutionId !== $context->parentExecutionId
                        || $job->originRequestId !== $context->originRequestId
                    )
                ) {
                    throw new InvalidArgumentException('Divergent Queue/event context.');
                }

                return [$definition->decode($payload['data']), $context];
            };

            $jobs->register(new Job(
                $listener->jobName(),
                $listener->version,
                static function (array $payload) use ($decode, $enabled): bool {
                    Config::check($enabled);
                    $decode($payload);

                    return true;
                },
                static function (array $payload, JobContext $job) use ($decode, $listener, $enabled, $monitor): void {
                    Config::check($enabled);
                    [$event, $context] = $decode($payload, $job);
                    $listener->invoke($event, $context, $monitor);
                },
            ));
        }
    }

    private function mutable(): void {
        if ($this->sealed) {
            throw new LogicException('Event registry is sealed.');
        }
    }

    /**
     * @param array<string, mixed> $payload
     * @param list<string> $keys
     */
    private static function keys(array $payload, array $keys): bool {
        return count($payload) === count($keys) && array_diff($keys, array_keys($payload)) === [];
    }
}
