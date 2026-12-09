<?php

declare(strict_types=1);

namespace Mammu\Realtime;

/**
 * Shared store contract for independent multi-device presence tracking.
 */
interface PresenceStoreInterface {
    /**
     * @param array<string, mixed> $metadata
     */
    public function putSession(
        string $channel,
        string $userId,
        string $deviceId,
        int $expiresAt,
        array $metadata = [],
    ): void;

    public function removeSession(string $channel, string $userId, string $deviceId): void;

    /**
     * @return array<string, array<string, array{expiresAt: int, metadata: array<string, mixed>}>>
     */
    public function getChannelSessions(string $channel, int $now): array;
}
