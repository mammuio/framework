<?php

declare(strict_types=1);

namespace Mammu\Operations;

/**
 * Immutable audit record for administrative actions (never sampled).
 */
final readonly class AuditEntry {
    /**
     * @param array<string, mixed> $context
     */
    public function __construct(
        public string $actorId,
        public string $action,
        public string $target,
        public string $result,
        public ?string $tenantId = null,
        public ?string $reason = null,
        public int $occurredAt = 0,
        public array $context = [],
    ) {
    }
}
