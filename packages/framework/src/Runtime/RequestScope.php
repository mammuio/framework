<?php

declare(strict_types=1);

namespace Mammu\Runtime;

use LogicException;

/**
 * Synchronous execution boundary: one active request per worker. Concurrent coroutines are not supported.
 */
final class RequestScope {
    private static bool $active = false;

    public static function active(): bool {
        return self::$active;
    }

    public static function begin(): void {
        if (self::$active) {
            throw new LogicException('A request is already active in this worker');
        }

        self::$active = true;
    }

    public static function end(): void {
        self::$active = false;
    }
}
