<?php

declare(strict_types=1);

namespace Mammu\Realtime;

use Throwable;

/**
 * Publishes the same message to several transports (e.g. Pusher and Mercure during a migration). A failing
 * transport does not stop the others; the result is rejected only when every transport failed, in which case the
 * last error is thrown. Capabilities are the intersection, so the manager never promises what one leg cannot do.
 */
final class BroadcastRealtimeTransport implements RealtimeTransportInterface {
    /** @param array<int, RealtimeTransportInterface> $transports */
    public function __construct(private readonly array $transports) {
        if ($transports === []) {
            throw RealtimeException::invalidPayload('BroadcastRealtimeTransport needs at least one transport.');
        }
    }

    public function name(): string {
        return 'broadcast:' . implode('+', array_map(static fn (RealtimeTransportInterface $transport): string => $transport->name(), $this->transports));
    }

    public function capabilities(): RealtimeCapabilities {
        $all = array_map(static fn (RealtimeTransportInterface $transport): RealtimeCapabilities => $transport->capabilities(), $this->transports);
        $every = static fn (callable $get): bool => !in_array(false, array_map($get, $all), true);

        return new RealtimeCapabilities(
            supportsPublicChannels: $every(static fn (RealtimeCapabilities $c): bool => $c->supportsPublicChannels),
            supportsPrivateChannels: $every(static fn (RealtimeCapabilities $c): bool => $c->supportsPrivateChannels),
            supportsMultiTopicPublish: $every(static fn (RealtimeCapabilities $c): bool => $c->supportsMultiTopicPublish),
            supportsPresence: $every(static fn (RealtimeCapabilities $c): bool => $c->supportsPresence),
            supportsClientEvents: $every(static fn (RealtimeCapabilities $c): bool => $c->supportsClientEvents),
            supportsReplay: $every(static fn (RealtimeCapabilities $c): bool => $c->supportsReplay),
            supportsNativeWorkerPublish: false,
        );
    }

    public function publish(RealtimeMessage $message): PublishResult {
        $first = null;
        $failure = null;
        $modes = [];

        foreach ($this->transports as $transport) {
            try {
                $result = $transport->publish($message);
                $first ??= $result;
                $modes[$transport->name()] = $result->accepted ? $result->transportMode : 'rejected';
            } catch (Throwable $exception) {
                $failure = $exception;
                $modes[$transport->name()] = 'failed';
            }
        }

        if ($first === null) {
            throw $failure instanceof RealtimeException ? $failure : RealtimeException::hubUnavailable($this->name(), $failure?->getMessage() ?? 'No transport accepted the message.', $failure);
        }

        return new PublishResult(
            accepted: $first->accepted,
            driver: $this->name(),
            topics: $message->topics,
            messageId: $first->messageId,
            transportMode: 'broadcast',
            meta: ['legs' => $modes],
        );
    }
}
