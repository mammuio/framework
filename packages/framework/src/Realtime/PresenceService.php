<?php

declare(strict_types=1);

namespace Mammu\Realtime;

/**
 * Independent multi-device presence service with heartbeat, TTL expiration, and user-level aggregation.
 */
final class PresenceService {
    public function __construct(
        private readonly PresenceStoreInterface $store,
        private readonly int $defaultTtlSeconds = 60,
    ) {
    }

    /**
     * @param array<string, mixed> $metadata
     */
    public function heartbeat(
        string $channel,
        string $userId,
        string $deviceId,
        array $metadata = [],
        ?int $ttlSeconds = null,
        ?int $now = null,
    ): void {
        $currentTime = $now ?? time();
        $ttl = max(1, $ttlSeconds ?? $this->defaultTtlSeconds);
        $this->store->putSession($channel, $userId, $deviceId, $currentTime + $ttl, $metadata);
    }

    public function leave(string $channel, string $userId, string $deviceId): void {
        $this->store->removeSession($channel, $userId, $deviceId);
    }

    public function isUserOnline(string $channel, string $userId, ?int $now = null): bool {
        $sessions = $this->store->getChannelSessions($channel, $now ?? time());

        return isset($sessions[$userId]) && $sessions[$userId] !== [];
    }

    /**
     * @return array<int, string>
     */
    public function onlineUsers(string $channel, ?int $now = null): array {
        $sessions = $this->store->getChannelSessions($channel, $now ?? time());

        return array_keys($sessions);
    }

    public function deviceCount(string $channel, string $userId, ?int $now = null): int {
        $sessions = $this->store->getChannelSessions($channel, $now ?? time());

        return isset($sessions[$userId]) ? count($sessions[$userId]) : 0;
    }
}
