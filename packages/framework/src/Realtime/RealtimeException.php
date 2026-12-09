<?php

declare(strict_types=1);

namespace Mammu\Realtime;

use RuntimeException;
use Throwable;

/**
 * Exception thrown when realtime publishing, authorization, or presence operations fail.
 */
final class RealtimeException extends RuntimeException {
    public static function unsupportedCapability(string $driver, string $capability): self {
        return new self(sprintf('Realtime driver "%s" does not support capability "%s".', $driver, $capability));
    }

    public static function hubUnavailable(string $driver, string $reason, ?Throwable $previous = null): self {
        return new self(
            sprintf('Realtime hub "%s" is unavailable: %s', $driver, $reason),
            0,
            $previous,
        );
    }

    public static function unauthorized(string $reason): self {
        return new self(sprintf('Realtime authorization failed: %s', $reason));
    }

    public static function invalidPayload(string $reason): self {
        return new self(sprintf('Invalid realtime payload: %s', $reason));
    }
}
