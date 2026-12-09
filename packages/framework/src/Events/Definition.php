<?php

declare(strict_types=1);

namespace Mammu\Events;

use Closure;
use InvalidArgumentException;
use Mammu\Queue\Config as QueueConfig;
use Mammu\Queue\Payload;

/**
 * Explicit codec: classes and constructors never come from persisted payload.
 */
final class Definition {
    public function __construct(
        public readonly string $name,
        public readonly int $version,
        public readonly string $eventClass,
        private readonly Closure $encode,
        private readonly Closure $decode,
        private readonly Closure $validate,
    ) {
        QueueConfig::queueName($name);
        if ($version < 1 || $version > 65535 || !class_exists($eventClass)) {
            throw new InvalidArgumentException('Invalid event class or version.');
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function encode(object $event): array {
        if ($event::class !== $this->eventClass) {
            throw new InvalidArgumentException('Divergent event type.');
        }
        $payload = ($this->encode)($event);
        if (!is_array($payload)) {
            throw new InvalidArgumentException('Codec must return an array.');
        }
        $this->decode($payload);

        return $payload;
    }

    /**
     * @param array<string, mixed> $payload
     */
    public function decode(array $payload): object {
        $payload = Payload::copy($payload, 65536);
        if (($this->validate)($payload) !== true) {
            throw new InvalidArgumentException('Invalid event payload.');
        }
        $event = ($this->decode)($payload);
        if (!is_object($event) || $event::class !== $this->eventClass) {
            throw new InvalidArgumentException('Codec returned a divergent event type.');
        }

        return $event;
    }
}
