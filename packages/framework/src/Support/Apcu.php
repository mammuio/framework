<?php

declare(strict_types=1);

namespace Mammu\Support;

/**
 * Thin, dependency-free wrapper around the optional APCu extension.
 */
final class Apcu {
    public static function isAvailable(): bool {
        if (!extension_loaded('apcu') || !function_exists('apcu_cache_info')) {
            return false;
        }

        if (PHP_SAPI === 'cli' && !filter_var(ini_get('apc.enable_cli'), FILTER_VALIDATE_BOOLEAN)) {
            return false;
        }

        return true;
    }

    /**
     * @return list<array<string, array{ttl: int, hits: int, created: int, size: int}>>|false
     */
    public static function getStorage(): array|false {
        if (!self::isAvailable()) {
            return false;
        }

        $cacheInfo = apcu_cache_info();
        if (!is_array($cacheInfo) || !isset($cacheInfo['cache_list']) || !is_array($cacheInfo['cache_list'])) {
            return false;
        }

        $items = [];

        /** @var array<string, mixed> $entry */
        foreach ($cacheInfo['cache_list'] as $entry) {
            $key = is_string($entry['info'] ?? null) ? $entry['info'] : '';
            $items[] = [
                $key => [
                    'ttl' => (int) ($entry['ttl'] ?? 0),
                    'hits' => (int) ($entry['num_hits'] ?? 0),
                    'created' => (int) ($entry['creation_time'] ?? 0),
                    'size' => (int) ($entry['mem_size'] ?? 0),
                ],
            ];
        }

        return $items;
    }

    /**
     * Deletes cached keys beginning with the given prefix and returns the deleted count.
     */
    public static function clear(?string $prefix = null): int|false {
        if (!self::isAvailable()) {
            return false;
        }

        if ($prefix === null || $prefix === '') {
            return 0;
        }

        $cacheInfo = apcu_cache_info();
        if (!is_array($cacheInfo) || !isset($cacheInfo['cache_list']) || !is_array($cacheInfo['cache_list'])) {
            return 0;
        }

        $deleted = 0;

        /** @var array<string, mixed> $entry */
        foreach ($cacheInfo['cache_list'] as $entry) {
            $key = $entry['info'] ?? null;
            if (!is_string($key) || !str_starts_with($key, $prefix)) {
                continue;
            }

            if (apcu_delete($key)) {
                $deleted++;
            }
        }

        return $deleted;
    }
}
