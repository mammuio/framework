<?php

declare(strict_types=1);

namespace Mammu\Operations;

/**
 * Result of evaluating an operational alert rule.
 */
final readonly class AlertEvaluation {
    public function __construct(
        public string $ruleId,
        public bool $triggered,
        public bool $suppressedByCooldown,
        public float $observedValue,
        public float $threshold,
        public string $severity,
    ) {
    }
}
