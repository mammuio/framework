<?php

declare(strict_types=1);

namespace Mammu\Operations;

use Mammu\Runtime\ResettableInterface;

/**
 * In-memory audit log for tests and single-process inspection.
 */
final class InMemoryAuditLog implements AuditLogInterface, ResettableInterface {
    /** @var array<int, AuditEntry> */
    private array $entries = [];

    public function record(AuditEntry $entry): void {
        $this->entries[] = $entry;
    }

    public function entries(): array {
        return $this->entries;
    }

    public function reset(): void {
        $this->entries = [];
    }
}
