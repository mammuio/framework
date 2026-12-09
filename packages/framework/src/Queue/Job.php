<?php

declare(strict_types=1);

namespace Mammu\Queue;

use Closure;
use InvalidArgumentException;

/**
 * Trusted job definition registered in code; payload never selects a PHP class.
 */
final class Job {
    public function __construct(
        public readonly string $name,
        public readonly int $version,
        private readonly Closure $validate,
        private readonly Closure $handle,
    ) {
        if (preg_match('/\A[a-z][a-z0-9._-]{0,63}\z/', $name) !== 1 || $version < 1 || $version > 65535) {
            throw new InvalidArgumentException('Invalid job name or version.');
        }
    }

    /**
     * @param array<string, mixed> $payload
     */
    public function validate(array $payload): void {
        if (($this->validate)($payload) !== true) {
            throw new InvalidArgumentException('Invalid payload for job ' . $this->name . '.');
        }
    }

    /**
     * @param array<string, mixed> $payload
     */
    public function handle(array $payload, JobContext $context): mixed {
        return ($this->handle)($payload, $context);
    }
}
