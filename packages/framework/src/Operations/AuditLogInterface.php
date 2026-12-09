<?php

declare(strict_types=1);

namespace Mammu\Operations;

/**
 * Contract for recording and querying administrative audit entries.
 */
interface AuditLogInterface {
    public function record(AuditEntry $entry): void;

    /**
     * @return array<int, AuditEntry>
     */
    public function entries(): array;
}
