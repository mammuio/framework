<?php

declare(strict_types=1);

namespace Mammu\Queue;

/**
 * Returned only after handler success; not a persistence receipt.
 */
final class DispatchResult {
    public function __construct(
        public readonly JobContext $context,
        public readonly mixed $value,
    ) {
    }
}
