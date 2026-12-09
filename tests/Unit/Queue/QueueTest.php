<?php

declare(strict_types=1);

namespace Tests\Unit\Queue;

use InvalidArgumentException;
use LogicException;
use Mammu\Foundation\ConfigRepository;
use Mammu\Queue\Config;
use Mammu\Queue\DispatchResult;
use Mammu\Queue\EnqueuedJob;
use Mammu\Queue\Job;
use Mammu\Queue\JobCancelled;
use Mammu\Queue\JobContext;
use Mammu\Queue\Payload;
use Mammu\Queue\Queue;
use Mammu\Queue\Registry;
use Mammu\Queue\Store;
use Mammu\Runtime\ResettableInterface;
use stdClass;

it('validates job definitions, registry, and payload limits', function (): void {
    $registry = new Registry();
    $job = new Job(
        'emails.send',
        1,
        static fn (array $payload): bool => is_string($payload['to'] ?? null),
        static fn (array $payload, JobContext $ctx): string => 'sent:' . $payload['to'] . ':' . $ctx->jobId,
    );

    $registry->register($job);
    expect($registry->get('emails.send', 1))->toBe($job);

    expect(fn () => $registry->register($job))->toThrow(InvalidArgumentException::class);
    expect(fn () => $registry->get('missing', 1))->toThrow(InvalidArgumentException::class);
    expect(fn () => new Job('Invalid Name', 1, static fn (): bool => true, static fn (): null => null))
        ->toThrow(InvalidArgumentException::class);

    $copied = Payload::copy(['to' => 'user@example.com', 'count' => 2], 1024);
    expect($copied)->toBe(['to' => 'user@example.com', 'count' => 2]);

    expect(fn () => Payload::copy(['bad' => new stdClass()], 1024))
        ->toThrow(InvalidArgumentException::class);
    expect(fn () => Payload::copy(['big' => str_repeat('a', 100)], 50))
        ->toThrow(InvalidArgumentException::class);
});

it('dispatches sync jobs with isolated execution and resettable services', function (): void {
    $registry = new Registry();
    $registry->register(new Job(
        'math.double',
        1,
        static fn (array $payload): bool => is_int($payload['n'] ?? null),
        static fn (array $payload): int => $payload['n'] * 2,
    ));

    $resetCount = 0;
    $resettable = new class ($resetCount) implements ResettableInterface {
        public function __construct(private int &$count) {
        }

        public function reset(): void {
            $this->count++;
        }
    };

    $queue = new Queue($registry, ['enabled' => true, 'driver' => 'sync']);
    $queue->registerResettable($resettable);

    $result = $queue->dispatch('math.double', ['n' => 21]);
    expect($result)->toBeInstanceOf(DispatchResult::class)
        ->and($result->value)->toBe(42)
        ->and($resetCount)->toBe(1);
});

it('rejects disabled queue or invalid sync options', function (): void {
    $registry = new Registry();
    $queue = Queue::fromRepository($registry, new ConfigRepository(['settings' => ['queue' => ['enabled' => false]]]));

    expect(fn () => $queue->dispatch('any', []))->toThrow(LogicException::class);

    $syncQueue = new Queue($registry, ['enabled' => true, 'driver' => 'sync']);
    expect(fn () => $syncQueue->dispatch('any', [], delaySeconds: 5))->toThrow(LogicException::class);
    expect(fn () => $syncQueue->batch([['name' => 'any', 'payload' => []]]))->toThrow(LogicException::class);
});

it('enqueues durable jobs and batches via injected Store', function (): void {
    $registry = new Registry();
    $registry->register(new Job(
        'report.build',
        1,
        static fn (array $payload): bool => is_string($payload['id'] ?? null),
        static fn (): bool => true,
    ));

    $store = new class () implements Store {
        public int $enqueued = 0;
        public int $groups = 0;

        public function enqueue(JobContext $context, array $payload, array $config, int $delay, ?string $dedup): EnqueuedJob {
            $this->enqueued++;

            return new EnqueuedJob($context->jobId, $context->correlationId);
        }

        public function publishOutbox(array $envelope): EnqueuedJob {
            return new EnqueuedJob('00000000000000000000000000000000', '00000000000000000000000000000000');
        }

        public function startWorker(string $queue): string {
            return 'w1';
        }

        public function touchWorker(string $id, bool $processed = false): void {
        }

        public function stopWorker(string $id): void {
        }

        public function reserve(string $queue, string $workerId, int $leaseSeconds): ?array {
            return null;
        }

        public function recover(string $queue): int {
            return 0;
        }

        public function heartbeat(array $job, int $leaseSeconds): bool {
            return true;
        }

        public function cancellationRequested(array $job): bool {
            return false;
        }

        public function cancel(string $id): bool {
            return true;
        }

        public function finish(array $job, string $outcome, string $reason, int $backoffSeconds): bool {
            return true;
        }

        public function status(string $queue): array {
            return [];
        }

        public function prune(int $days, int $limit = 1000): int {
            return 0;
        }

        public function job(string $id): ?array {
            return null;
        }

        public function executionId(array $job): string {
            return '';
        }

        public function configureQueue(string $queue, int $concurrency, int $rate, int $windowSeconds): void {
        }

        public function enqueueGroup(string $id, array $jobs, bool $chain, bool $failFast): void {
            $this->groups++;
        }

        public function group(string $id): ?array {
            return null;
        }

        public function cancelGroup(string $id): bool {
            return true;
        }
    };

    $queue = new Queue($registry, ['enabled' => true, 'driver' => 'mysql'], $store);
    $receipt = $queue->dispatch('report.build', ['id' => 'r1'], delaySeconds: 10);
    expect($receipt)->toBeInstanceOf(EnqueuedJob::class)
        ->and($store->enqueued)->toBe(1);

    $groupId = $queue->chain([['name' => 'report.build', 'payload' => ['id' => 'r2']]]);
    expect(strlen($groupId))->toBe(32)
        ->and($store->groups)->toBe(1);
});

it('observes cancellation in JobContext and validates Config bounds', function (): void {
    $ctx = new JobContext('a.b', 1, 'default', 0, isCancellationRequested: static fn (): bool => true);
    expect($ctx->cancellationRequested())->toBeTrue();
    expect(fn () => $ctx->throwIfCancellationRequested())->toThrow(JobCancelled::class);

    expect(fn () => Config::fromArray(['enabled' => true, 'maxAttempts' => 0]))
        ->toThrow(InvalidArgumentException::class);
    expect(fn () => Config::queueName('Invalid Queue'))
        ->toThrow(InvalidArgumentException::class);
});
