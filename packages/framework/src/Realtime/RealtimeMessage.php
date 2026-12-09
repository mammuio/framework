<?php

declare(strict_types=1);

namespace Mammu\Realtime;

/**
 * Immutable realtime message envelope.
 */
final readonly class RealtimeMessage {
    /**
     * @param array<int, string> $topics
     * @param array<string, mixed> $data
     */
    public function __construct(
        public array $topics,
        public string $event,
        public array $data = [],
        public ?string $id = null,
        public bool $private = false,
        public ?string $type = null,
        public ?int $retryMs = null,
    ) {
    }
}
