<?php

declare(strict_types=1);

namespace Mammu\Queue;

/**
 * Local write receipt; only durable after caller commit.
 */
final class OutboxEntry {
    public function __construct(
        public readonly string $jobId,
        public readonly string $correlationId,
    ) {
    }
}
