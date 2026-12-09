<?php

declare(strict_types=1);

namespace Mammu\Monitor\Notification;

/**
 * Limits the repetition of equal alerts.
 *
 * The project may provide its own (for example in Redis or a table, to work
 * across servers) through the `Dispatcher` constructor.
 */
interface ThrottleInterface {
    /**
     * Tries to release an alert for `$key`. Returns null while still inside the
     * window (the alert must be suppressed and counted); otherwise opens the
     * `$seconds` window and returns how many alerts were suppressed in the
     * previous window. Never throws: when in doubt, releases (returns 0).
     */
    public function acquire(string $key, int $seconds): ?int;
}
