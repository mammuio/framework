<?php

declare(strict_types=1);

namespace Mammu\Realtime;

/**
 * Transport contract for realtime hubs (Null, InMemory, Pusher-compatible, Mercure).
 */
interface RealtimeTransportInterface {
    public function name(): string;

    public function capabilities(): RealtimeCapabilities;

    public function publish(RealtimeMessage $message): PublishResult;
}
