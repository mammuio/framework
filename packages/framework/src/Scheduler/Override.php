<?php

declare(strict_types=1);

namespace Mammu\Scheduler;

use DateTimeImmutable;
use InvalidArgumentException;

/**
 * Administrative snapshot external to the task definition; consumer persists and authorizes changes.
 */
final class Override {
    public function __construct(
        public readonly ?bool $enabled = null,
        public readonly bool $paused = false,
        public readonly ?int $priority = null,
        public readonly ?DateTimeImmutable $resumeAt = null,
    ) {
        if ($resumeAt !== null && $resumeAt->format('u') !== '000000') {
            throw new InvalidArgumentException('Resume time requires whole seconds.');
        }
        if ($priority !== null && ($priority < -32768 || $priority > 32767)) {
            throw new InvalidArgumentException('Invalid priority.');
        }
    }

    public function active(Task $task, DateTimeImmutable $now): bool {
        return ($this->enabled ?? $task->enabled)
            && (!$this->paused || ($this->resumeAt !== null && $now >= $this->resumeAt));
    }
}
