<?php

declare(strict_types=1);

namespace Mammu\Queue;

/**
 * Receipt after operational commit; does not mean the handler has executed.
 */
final class EnqueuedJob {
    public function __construct(
        public readonly string $jobId,
        public readonly string $correlationId,
        public readonly bool $deduplicated = false,
    ) {
    }
}
