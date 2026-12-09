<?php

declare(strict_types=1);

namespace Mammu\Realtime;

/**
 * Declares explicit transport capabilities so callers never rely on simulated equivalence.
 */
final readonly class RealtimeCapabilities {
    public function __construct(
        public bool $supportsPublicChannels = true,
        public bool $supportsPrivateChannels = false,
        public bool $supportsMultiTopicPublish = false,
        public bool $supportsPresence = false,
        public bool $supportsClientEvents = false,
        public bool $supportsReplay = false,
        public bool $supportsNativeWorkerPublish = false,
    ) {
    }
}
