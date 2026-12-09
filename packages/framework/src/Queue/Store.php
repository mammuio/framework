<?php

declare(strict_types=1);

namespace Mammu\Queue;

/**
 * Operational contract consumed by the supervisor and relay.
 */
interface Store {
    /**
     * @param array<string, mixed> $payload
     * @param array<string, mixed> $config
     */
    public function enqueue(JobContext $context, array $payload, array $config, int $delay, ?string $dedup): EnqueuedJob;

    /**
     * @param array<string, mixed> $envelope
     */
    public function publishOutbox(array $envelope): EnqueuedJob;

    public function startWorker(string $queue): string;

    public function touchWorker(string $id, bool $processed = false): void;

    public function stopWorker(string $id): void;

    /**
     * @return array<string, mixed>|null
     */
    public function reserve(string $queue, string $workerId, int $leaseSeconds): ?array;

    public function recover(string $queue): int;

    /**
     * @param array<string, mixed> $job
     */
    public function heartbeat(array $job, int $leaseSeconds): bool;

    /**
     * @param array<string, mixed> $job
     */
    public function cancellationRequested(array $job): bool;

    public function cancel(string $id): bool;

    /**
     * @param array<string, mixed> $job
     */
    public function finish(array $job, string $outcome, string $reason, int $backoffSeconds): bool;

    /**
     * @return array<string, mixed>
     */
    public function status(string $queue): array;

    public function prune(int $days, int $limit = 1000): int;

    /**
     * @return array<string, mixed>|null
     */
    public function job(string $id): ?array;

    /**
     * @param array<string, mixed> $job
     */
    public function executionId(array $job): string;

    public function configureQueue(string $queue, int $concurrency, int $rate, int $windowSeconds): void;

    /**
     * @param list<array<string, mixed>> $jobs
     */
    public function enqueueGroup(string $id, array $jobs, bool $chain, bool $failFast): void;

    /**
     * @return array<string, mixed>|null
     */
    public function group(string $id): ?array;

    public function cancelGroup(string $id): bool;
}
