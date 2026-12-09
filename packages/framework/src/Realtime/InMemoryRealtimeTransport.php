<?php

declare(strict_types=1);

namespace Mammu\Realtime;

use Mammu\Runtime\ResettableInterface;

/**
 * In-memory realtime transport for deterministic unit and integration tests.
 */
final class InMemoryRealtimeTransport implements RealtimeTransportInterface, ResettableInterface {
    /** @var array<int, array{message: RealtimeMessage, result: PublishResult}> */
    private array $published = [];

    public function name(): string {
        return 'in_memory';
    }

    public function capabilities(): RealtimeCapabilities {
        return new RealtimeCapabilities(
            supportsPublicChannels: true,
            supportsPrivateChannels: true,
            supportsMultiTopicPublish: true,
            supportsPresence: false,
            supportsClientEvents: false,
            supportsReplay: true,
            supportsNativeWorkerPublish: false,
        );
    }

    public function publish(RealtimeMessage $message): PublishResult {
        if ($message->topics === []) {
            throw RealtimeException::invalidPayload('At least one topic is required.');
        }

        $messageId = $message->id ?? 'mem-' . bin2hex(random_bytes(8));
        $result = new PublishResult(
            accepted: true,
            driver: $this->name(),
            topics: $message->topics,
            messageId: $messageId,
            transportMode: 'memory',
        );

        $this->published[] = [
            'message' => $message,
            'result' => $result,
        ];

        return $result;
    }

    /**
     * @return array<int, array{message: RealtimeMessage, result: PublishResult}>
     */
    public function published(): array {
        return $this->published;
    }

    public function reset(): void {
        $this->published = [];
    }
}
