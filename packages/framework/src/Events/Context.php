<?php

declare(strict_types=1);

namespace Mammu\Events;

use InvalidArgumentException;
use Mammu\Monitor\Monitor;
use Mammu\Queue\JobContext;

/**
 * Event identity is stable across redeliveries; execution identifies the attempt.
 */
final class Context {
    public readonly string $eventId;
    public readonly string $correlationId;

    public function __construct(
        ?string $eventId = null,
        ?string $correlationId = null,
        public readonly ?string $causationId = null,
        public readonly ?string $parentExecutionId = null,
        public readonly ?string $originRequestId = null,
        public readonly ?JobContext $job = null,
    ) {
        $this->eventId = $eventId ?? bin2hex(random_bytes(16));
        $this->correlationId = $correlationId ?? $this->eventId;

        foreach ([$this->eventId, $causationId, $parentExecutionId] as $id) {
            if ($id !== null && preg_match('/\A[a-f0-9]{32}\z/', $id) !== 1) {
                throw new InvalidArgumentException('Invalid event, causation, or execution ID.');
            }
        }

        if (
            preg_match('/\A[A-Za-z0-9_-]{1,64}\z/', $this->correlationId) !== 1
            || ($originRequestId !== null && preg_match('/\A[A-Za-z0-9-]{8,64}\z/', $originRequestId) !== 1)
        ) {
            throw new InvalidArgumentException('Invalid correlation or origin request ID.');
        }
    }

    public function child(?Monitor $monitor = null): self {
        return new self(
            correlationId: $this->correlationId,
            causationId: $this->eventId,
            parentExecutionId: $this->job->executionId ?? $monitor?->executionId() ?? $this->parentExecutionId,
            originRequestId: $this->originRequestId,
        );
    }

    /**
     * @return array{
     *     eventId: string,
     *     correlationId: string,
     *     causationId: ?string,
     *     parentExecutionId: ?string,
     *     originRequestId: ?string
     * }
     */
    public function envelope(): array {
        return [
            'eventId' => $this->eventId,
            'correlationId' => $this->correlationId,
            'causationId' => $this->causationId,
            'parentExecutionId' => $this->parentExecutionId,
            'originRequestId' => $this->originRequestId,
        ];
    }
}
