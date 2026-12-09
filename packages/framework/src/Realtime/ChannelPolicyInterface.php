<?php

declare(strict_types=1);

namespace Mammu\Realtime;

/**
 * Application rule deciding whether the current subscriber may listen to a channel (topic).
 * Public channels return true; private ones check ownership or membership in the application.
 */
interface ChannelPolicyInterface {
    public function allows(string $channel): bool;
}
