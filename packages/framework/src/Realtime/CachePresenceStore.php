<?php

declare(strict_types=1);

namespace Mammu\Realtime;

use Psr\SimpleCache\CacheInterface;

/**
 * PSR-16 backed presence store for multi-worker and multi-instance deployments.
 */
final class CachePresenceStore implements PresenceStoreInterface {
    public function __construct(
        private readonly CacheInterface $cache,
        private readonly string $prefix = 'mammu_presence_',
        private readonly int $channelTtlSeconds = 3600,
    ) {
    }

    public function putSession(
        string $channel,
        string $userId,
        string $deviceId,
        int $expiresAt,
        array $metadata = [],
    ): void {
        $key = $this->channelKey($channel);
        $sessions = $this->readRaw($key);
        $sessions[$userId][$deviceId] = [
            'expiresAt' => $expiresAt,
            'metadata' => $metadata,
        ];
        $this->cache->set($key, $sessions, $this->channelTtlSeconds);
    }

    public function removeSession(string $channel, string $userId, string $deviceId): void {
        $key = $this->channelKey($channel);
        $sessions = $this->readRaw($key);
        unset($sessions[$userId][$deviceId]);
        if (isset($sessions[$userId]) && $sessions[$userId] === []) {
            unset($sessions[$userId]);
        }

        if ($sessions === []) {
            $this->cache->delete($key);

            return;
        }

        $this->cache->set($key, $sessions, $this->channelTtlSeconds);
    }

    public function getChannelSessions(string $channel, int $now): array {
        $key = $this->channelKey($channel);
        $sessions = $this->readRaw($key);
        $active = [];
        $dirty = false;

        foreach ($sessions as $userId => $devices) {
            foreach ($devices as $deviceId => $session) {
                if ($session['expiresAt'] <= $now) {
                    $dirty = true;
                    continue;
                }
                $active[$userId][$deviceId] = $session;
            }
        }

        if ($dirty) {
            if ($active === []) {
                $this->cache->delete($key);
            } else {
                $this->cache->set($key, $active, $this->channelTtlSeconds);
            }
        }

        return $active;
    }

    private function channelKey(string $channel): string {
        return $this->prefix . hash('sha256', $channel);
    }

    /**
     * @return array<string, array<string, array{expiresAt: int, metadata: array<string, mixed>}>>
     */
    private function readRaw(string $key): array {
        $raw = $this->cache->get($key, []);

        return is_array($raw) ? $raw : [];
    }
}
