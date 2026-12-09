<?php

declare(strict_types=1);

namespace Mammu\Events;

use Closure;
use InvalidArgumentException;
use Mammu\Monitor\Monitor;
use Mammu\Queue\Config as QueueConfig;
use Throwable;

final class Listener {
    public function __construct(
        public readonly string $name,
        public readonly string $eventName,
        public readonly int $eventVersion,
        private readonly Closure $handle,
        public readonly int $version = 1,
        public readonly int $priority = 0,
        public readonly bool $async = false,
        public readonly string $queue = 'default',
    ) {
        // The events. prefix must fit within the 64-byte job name limit.
        QueueConfig::queueName($name);
        QueueConfig::queueName($queue);
        if (strlen($name) > 57 || $version < 1 || $version > 65535 || $priority < -32768 || $priority > 32767) {
            throw new InvalidArgumentException('Invalid listener name, version, or priority.');
        }
    }

    public function jobName(): string {
        return 'events.' . $this->name;
    }

    public function invoke(object $event, Context $context, ?Monitor $monitor = null): void {
        $start = hrtime(true);
        $status = 200;
        try {
            ($this->handle)($event, $context);
        } catch (Throwable $error) {
            $status = 500;
            $monitor?->exception($error);
            throw $error;
        } finally {
            $monitor?->external(
                'listener',
                $this->eventName . '.v' . $this->eventVersion . '/' . $this->name . '.v' . $this->version,
                (hrtime(true) - $start) / 1e6,
                $status,
            );
        }
    }
}
