<?php

declare(strict_types=1);

namespace Mammu\Realtime;

use Mammu\Runtime\ResettableInterface;

/**
 * In-memory presence store for tests and single-process development.
 */
final class InMemoryPresenceStore implements PresenceStoreInterface, ResettableInterface {
    /** @var array<string, array<string, array<string, array{expiresAt: int, metadata: array<string, mixed>}>>> */
    private array $channels = [];

    public function putSession(
        string $channel,
        string $userId,
        string $deviceId,
        int $expiresAt,
        array $metadata = [],
    ): void {
        $this->channels[$channel][$userId][$deviceId] = [
            'expiresAt' => $expiresAt,
            'metadata' => $metadata,
        ];
    }

    public function removeSession(string $channel, string $userId, string $deviceId): void {
        unset($this->channels[$channel][$userId][$deviceId]);
        if (isset($this->channels[$channel][$userId]) && $this->channels[$channel][$userId] === []) {
            unset($this->channels[$channel][$userId]);
        }
        if (isset($this->channels[$channel]) && $this->channels[$channel] === []) {
            unset($this->channels[$channel]);
        }
    }

    public function getChannelSessions(string $channel, int $now): array {
        if (!isset($this->channels[$channel])) {
            return [];
        }

        $active = [];
        foreach ($this->channels[$channel] as $userId => $devices) {
            foreach ($devices as $deviceId => $session) {
                if ($session['expiresAt'] <= $now) {
                    unset($this->channels[$channel][$userId][$deviceId]);
                    continue;
                }
                $active[$userId][$deviceId] = $session;
            }
            if (isset($this->channels[$channel][$userId]) && $this->channels[$channel][$userId] === []) {
                unset($this->channels[$channel][$userId]);
            }
        }

        return $active;
    }

    public function reset(): void {
        $this->channels = [];
    }
}
