<?php

declare(strict_types=1);

namespace Mammu\Operations;

/**
 * Granular authorization for administrative operations with tenant isolation.
 */
final class OperationsAuthorizer {
    /**
     * @param array<int, string> $grantedPermissions
     */
    public function isAllowed(
        ?string $actorId,
        string $operation,
        array $grantedPermissions,
        ?string $actorTenantId = null,
        ?string $targetTenantId = null,
    ): bool {
        if ($actorId === null || trim($actorId) === '') {
            return false;
        }

        if ($targetTenantId !== null && $targetTenantId !== '' && $actorTenantId !== $targetTenantId) {
            return false;
        }

        if (in_array('*', $grantedPermissions, true)) {
            return true;
        }

        return in_array($operation, $grantedPermissions, true);
    }
}
