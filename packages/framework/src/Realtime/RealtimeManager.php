<?php

declare(strict_types=1);

namespace Mammu\Realtime;

/**
 * Coordinates realtime publishing with explicit capability enforcement.
 */
final class RealtimeManager {
    public function __construct(
        private readonly RealtimeTransportInterface $transport,
    ) {
    }

    public function transport(): RealtimeTransportInterface {
        return $this->transport;
    }

    public function capabilities(): RealtimeCapabilities {
        return $this->transport->capabilities();
    }

    public function publish(RealtimeMessage $message): PublishResult {
        $capabilities = $this->transport->capabilities();

        if ($this->transport->name() === 'null') {
            return $this->transport->publish($message);
        }

        if ($message->private && !$capabilities->supportsPrivateChannels) {
            throw RealtimeException::unsupportedCapability($this->transport->name(), 'privateChannels');
        }

        if (count($message->topics) > 1 && !$capabilities->supportsMultiTopicPublish) {
            throw RealtimeException::unsupportedCapability($this->transport->name(), 'multiTopicPublish');
        }

        return $this->transport->publish($message);
    }
}
