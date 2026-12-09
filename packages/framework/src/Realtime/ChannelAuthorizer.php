<?php

declare(strict_types=1);

namespace Mammu\Realtime;

/**
 * Server-side channel/topic authorization enforcing tenant and user boundaries.
 */
final class ChannelAuthorizer {
    /**
     * @param array<int, string> $allowedTopics
     */
    public function authorizeSubscribe(
        string $topic,
        ?string $tenantId,
        ?string $userId,
        array $allowedTopics = [],
    ): bool {
        if ($userId === null || trim($userId) === '') {
            return false;
        }

        if ($allowedTopics !== [] && in_array($topic, $allowedTopics, true)) {
            return true;
        }

        if ($tenantId !== null && $tenantId !== '') {
            $tenantPrefix = 'tenant.' . $tenantId . '.';
            if (str_starts_with($topic, $tenantPrefix)) {
                return true;
            }
        }

        return str_starts_with($topic, 'user.' . $userId . '.') || $topic === 'user.' . $userId;
    }

    /**
     * @param array<int, string> $allowedTopics
     */
    public function authorizePublish(
        string $topic,
        ?string $tenantId,
        ?string $actorId,
        array $allowedTopics = [],
    ): bool {
        if ($actorId === null || trim($actorId) === '') {
            return false;
        }

        return $this->authorizeSubscribe($topic, $tenantId, $actorId, $allowedTopics);
    }
}
