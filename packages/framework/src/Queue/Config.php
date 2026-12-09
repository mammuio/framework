<?php

declare(strict_types=1);

namespace Mammu\Queue;

use Closure;
use InvalidArgumentException;
use LogicException;
use Mammu\Foundation\ConfigRepository;
use RuntimeException;

final class Config {
    /**
     * @return array<string, mixed>
     */
    public static function fromRepository(ConfigRepository $repository, bool $requireEnabled = true): array {
        $config = $repository->get('settings.queue');
        if ($config === false || $config === null) {
            $config = [];
        }
        if (!is_array($config)) {
            throw new InvalidArgumentException('settings.queue must be an array.');
        }

        return self::fromArray($config, $requireEnabled);
    }

    /**
     * @param array<string, mixed> $config
     *
     * @return array<string, mixed>
     */
    public static function fromArray(array $config, bool $requireEnabled = true): array {
        if (array_key_exists('enabled', $config) && !is_bool($config['enabled'])) {
            throw new InvalidArgumentException('settings.queue.enabled must be a boolean.');
        }
        if ($requireEnabled && !($config['enabled'] ?? false)) {
            throw new LogicException('Queue is disabled; configure settings.queue.enabled = true.');
        }

        $config += [
            'enabled' => false,
            'driver' => 'sync',
            'database' => 'default',
            'maxPayloadBytes' => 65536,
            'maxAttempts' => 3,
            'timeoutSeconds' => 60,
            'leaseSeconds' => 30,
            'backoffSeconds' => 5,
        ];

        $bounds = [
            'maxPayloadBytes' => [1, 1048576],
            'maxAttempts' => [1, 100],
            'timeoutSeconds' => [1, 86400],
            'leaseSeconds' => [3, 3600],
            'backoffSeconds' => [1, 3600],
        ];
        foreach ($bounds as $key => [$min, $max]) {
            if (!is_int($config[$key]) || $config[$key] < $min || $config[$key] > $max) {
                throw new InvalidArgumentException("settings.queue.{$key} must be an integer between {$min} and {$max}.");
            }
        }

        if (!in_array($config['driver'], ['sync', 'mysql', 'redis'], true)) {
            throw new RuntimeException('Queue driver unavailable; use sync, mysql, or redis.');
        }
        if (!is_string($config['database']) || $config['database'] === '') {
            throw new InvalidArgumentException('settings.queue.database is invalid.');
        }
        if (isset($config['outboxControlDatabase']) && (!is_string($config['outboxControlDatabase']) || $config['outboxControlDatabase'] === '')) {
            throw new InvalidArgumentException('settings.queue.outboxControlDatabase is invalid.');
        }

        return $config;
    }

    public static function registryFromRepository(ConfigRepository $repository): Registry {
        $factory = $repository->get('settings.queue.registry');
        if (!$factory instanceof Closure) {
            throw new LogicException('Configure settings.queue.registry as a Closure returning Registry.');
        }
        $registry = $factory();
        if (!$registry instanceof Registry) {
            throw new LogicException('Factory must return a Queue Registry.');
        }

        return $registry;
    }

    public static function queueName(string $queue): void {
        if (preg_match('/\A[a-z][a-z0-9._-]{0,63}\z/', $queue) !== 1) {
            throw new InvalidArgumentException('Invalid queue name.');
        }
    }
}
