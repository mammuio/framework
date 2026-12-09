<?php

declare(strict_types=1);

namespace Mammu\Realtime;

/**
 * Issues a short-lived Mercure subscriber JWT limited to the channels a {@see ChannelPolicyInterface} allows.
 * Channels are used as topics unchanged. A denied channel is reported, never silently granted.
 */
final class SubscriberTokenIssuer {
    public function __construct(
        private readonly RealtimeJwtService $jwt,
        private readonly int $ttlSeconds = 600,
        private readonly int $maxChannels = 50,
    ) {
    }

    /**
     * @param array<int, mixed> $channels
     * @return array{token: string, topics: array<int, string>, denied: array<int, string>, expiresAt: int}
     */
    public function issue(array $channels, ChannelPolicyInterface $policy): array {
        $allowed = [];
        $denied = [];

        foreach (array_slice(array_values(array_unique(array_filter($channels, 'is_string'))), 0, $this->maxChannels) as $channel) {
            if (preg_match('/^[A-Za-z0-9_.:-]{1,160}$/', $channel) === 1 && $policy->allows($channel)) {
                $allowed[] = $channel;
            } else {
                $denied[] = $channel;
            }
        }

        return [
            'token' => $this->jwt->createSubscriberToken($allowed, $this->ttlSeconds),
            'topics' => $allowed,
            'denied' => $denied,
            'expiresAt' => time() + $this->ttlSeconds,
        ];
    }
}
