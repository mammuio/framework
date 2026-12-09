<?php

declare(strict_types=1);

namespace Mammu\Operations;

/**
 * Threshold-based operational alert rule with cooldown deduplication.
 */
final readonly class AlertRule {
    public function __construct(
        public string $id,
        public string $metric,
        public float $threshold,
        public int $cooldownSeconds = 300,
        public string $severity = 'warning',
    ) {
    }
}
