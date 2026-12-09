<?php

declare(strict_types=1);

namespace Mammu\Operations;

use Mammu\Runtime\ResettableInterface;

/**
 * Evaluates operational metrics against alert rules with cooldown deduplication to prevent alert storms.
 */
final class AlertEvaluator implements ResettableInterface {
    /** @var array<string, int> */
    private array $lastTriggeredAt = [];

    public function evaluate(AlertRule $rule, float $observedValue, ?int $now = null): AlertEvaluation {
        $currentTime = $now ?? time();
        $exceeded = $observedValue >= $rule->threshold;

        if (!$exceeded) {
            return new AlertEvaluation(
                ruleId: $rule->id,
                triggered: false,
                suppressedByCooldown: false,
                observedValue: $observedValue,
                threshold: $rule->threshold,
                severity: $rule->severity,
            );
        }

        $lastFired = $this->lastTriggeredAt[$rule->id] ?? null;
        if ($lastFired !== null && ($currentTime - $lastFired) < $rule->cooldownSeconds) {
            return new AlertEvaluation(
                ruleId: $rule->id,
                triggered: false,
                suppressedByCooldown: true,
                observedValue: $observedValue,
                threshold: $rule->threshold,
                severity: $rule->severity,
            );
        }

        $this->lastTriggeredAt[$rule->id] = $currentTime;

        return new AlertEvaluation(
            ruleId: $rule->id,
            triggered: true,
            suppressedByCooldown: false,
            observedValue: $observedValue,
            threshold: $rule->threshold,
            severity: $rule->severity,
        );
    }

    public function reset(): void {
        $this->lastTriggeredAt = [];
    }
}
