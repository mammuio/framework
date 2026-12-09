<?php

declare(strict_types=1);

namespace Mammu\Operations;

use RuntimeException;

/**
 * Exception thrown when administrative operations are disabled, unauthorized, or invalid.
 */
final class OperationsException extends RuntimeException {
    public static function disabled(): self {
        return new self('Operations module is disabled.');
    }

    public static function unauthorized(string $operation, ?string $actorId): self {
        return new self(sprintf(
            'Actor "%s" is not authorized to perform operation "%s".',
            $actorId ?? 'anonymous',
            $operation,
        ));
    }

    public static function unknownCommand(string $command): self {
        return new self(sprintf('Operation command "%s" is not registered.', $command));
    }
}
