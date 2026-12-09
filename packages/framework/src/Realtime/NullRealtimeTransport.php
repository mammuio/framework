<?php

declare(strict_types=1);

namespace Mammu\Realtime;

/**
 * Explicit no-op realtime transport used when realtime publishing is disabled.
 */
final class NullRealtimeTransport implements RealtimeTransportInterface {
    public function name(): string {
        return 'null';
    }

    public function capabilities(): RealtimeCapabilities {
        return new RealtimeCapabilities(
            supportsPublicChannels: false,
            supportsPrivateChannels: false,
            supportsMultiTopicPublish: false,
            supportsPresence: false,
            supportsClientEvents: false,
            supportsReplay: false,
            supportsNativeWorkerPublish: false,
        );
    }

    public function publish(RealtimeMessage $message): PublishResult {
        $messageId = $message->id ?? 'null-' . bin2hex(random_bytes(8));

        return new PublishResult(
            accepted: false,
            driver: $this->name(),
            topics: $message->topics,
            messageId: $messageId,
            transportMode: 'null',
            meta: ['disabled' => true],
        );
    }
}
