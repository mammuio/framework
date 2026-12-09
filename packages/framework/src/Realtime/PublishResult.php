<?php

declare(strict_types=1);

namespace Mammu\Realtime;

/**
 * Result of a realtime publish operation.
 */
final readonly class PublishResult {
    /**
     * @param array<int, string> $topics
     * @param array<string, mixed> $meta
     */
    public function __construct(
        public bool $accepted,
        public string $driver,
        public array $topics,
        public string $messageId,
        public string $transportMode = 'http',
        public array $meta = [],
    ) {
    }
}
