<?php

declare(strict_types=1);

namespace Mammu\Queue;

use Closure;
use InvalidArgumentException;

/**
 * Explicit identity of a job attempt, independent of Monitor sampling.
 */
final class JobContext {
    public readonly string $jobId;
    public readonly string $executionId;
    public readonly string $correlationId;
    public readonly int $attempt;

    public function __construct(
        public readonly string $name,
        public readonly int $version,
        public readonly string $queue,
        public readonly int $priority,
        ?string $correlationId = null,
        public readonly ?string $parentExecutionId = null,
        public readonly ?string $originRequestId = null,
        ?string $jobId = null,
        ?string $executionId = null,
        int $attempt = 1,
        private readonly ?Closure $isCancellationRequested = null,
    ) {
        $correlationPatterns = [
            [$correlationId, '/\A[A-Za-z0-9_-]{1,64}\z/'],
            [$parentExecutionId, '/\A[a-f0-9]{32}\z/'],
            [$originRequestId, '/\A[A-Za-z0-9-]{8,64}\z/'],
        ];
        foreach ($correlationPatterns as [$id, $pattern]) {
            if ($id !== null && preg_match($pattern, $id) !== 1) {
                throw new InvalidArgumentException('Invalid correlation identifier.');
            }
        }

        foreach ([$jobId, $executionId] as $id) {
            if ($id !== null && preg_match('/\A[a-f0-9]{32}\z/', $id) !== 1) {
                throw new InvalidArgumentException('Invalid job or execution ID.');
            }
        }

        if ($attempt < 1 || $attempt > 100) {
            throw new InvalidArgumentException('Invalid attempt number.');
        }

        $this->jobId = $jobId ?? bin2hex(random_bytes(16));
        $this->executionId = $executionId ?? bin2hex(random_bytes(16));
        $this->correlationId = $correlationId ?? $this->jobId;
        $this->attempt = $attempt;
    }

    /**
     * Cancellation observed by the handler; does not roll back already committed effects.
     */
    public function cancellationRequested(): bool {
        return $this->isCancellationRequested !== null && ($this->isCancellationRequested)();
    }

    public function throwIfCancellationRequested(): void {
        if ($this->cancellationRequested()) {
            throw new JobCancelled('Cancellation requested.');
        }
    }
}
