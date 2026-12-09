<?php

declare(strict_types=1);

namespace Mammu\Scheduler;

use Closure;
use InvalidArgumentException;
use LogicException;
use Mammu\Foundation\ConfigRepository;
use Mammu\Queue\Config as QueueConfig;

final class Config {
    /**
     * @return array<string, mixed>
     */
    public static function fromRepository(ConfigRepository $repository, bool $requireEnabled = true): array {
        $config = $repository->get('settings.scheduler');
        if ($config === false || $config === null) {
            $config = [];
        }
        if (!is_array($config)) {
            throw new InvalidArgumentException('settings.scheduler must be an array.');
        }

        return self::fromArray($config, $requireEnabled);
    }

    /**
     * @param array<string, mixed> $config
     *
     * @return array<string, mixed>
     */
    public static function fromArray(array $config, bool $requireEnabled = true): array {
        $config += [
            'enabled' => false,
            'scope' => 'default',
            'database' => 'default',
            'lookbackSeconds' => 60,
            'maxOccurrences' => 1000,
            'overrides' => [],
            'concurrency' => 0,
            'categoryConcurrency' => [],
        ];

        if (!is_bool($config['enabled'])) {
            throw new InvalidArgumentException('settings.scheduler.enabled must be a boolean.');
        }
        if ($requireEnabled && !$config['enabled']) {
            throw new LogicException('Scheduler is disabled; configure settings.scheduler.enabled = true.');
        }
        if (!$requireEnabled && !$config['enabled']) {
            return $config;
        }
        if (!is_string($config['scope'])) {
            throw new InvalidArgumentException('Invalid Scheduler scope.');
        }
        if (!is_string($config['database']) || $config['database'] === '') {
            throw new InvalidArgumentException('Invalid Scheduler database.');
        }
        if (!is_array($config['categoryConcurrency'])) {
            throw new InvalidArgumentException('categoryConcurrency requires a map.');
        }

        foreach (array_merge($config['categoryConcurrency'], ['__global' => $config['concurrency']]) as $category => $limit) {
            if ($category !== '__global') {
                QueueConfig::queueName((string) $category);
            }
            if (!is_int($limit) || $limit < 0 || $limit > 100000) {
                throw new InvalidArgumentException('Invalid Scheduler concurrency.');
            }
        }

        foreach (['authorizeTrigger', 'notify'] as $callback) {
            if (isset($config[$callback]) && !$config[$callback] instanceof Closure) {
                throw new InvalidArgumentException($callback . ' requires a Closure.');
            }
        }

        QueueConfig::queueName($config['scope']);
        foreach (['lookbackSeconds' => 31536000, 'maxOccurrences' => 10000] as $key => $max) {
            if (!is_int($config[$key]) || $config[$key] < 1 || $config[$key] > $max) {
                throw new InvalidArgumentException('Invalid limit: ' . $key);
            }
        }

        return $config;
    }

    /**
     * @param array<string, mixed> $config
     */
    public static function registry(array $config): Registry {
        $factory = $config['registry'] ?? null;
        if (!$factory instanceof Closure || !(($registry = $factory()) instanceof Registry)) {
            throw new LogicException('Configure settings.scheduler.registry as a Closure returning Scheduler Registry.');
        }

        return $registry;
    }

    /**
     * @param array<string, mixed> $config
     *
     * @return array<string, Override>
     */
    public static function overrides(array $config, Registry $registry): array {
        $overrides = $config['overrides'] ?? [];
        if ($overrides instanceof Closure) {
            $overrides = $overrides();
        }
        if (!is_array($overrides)) {
            throw new InvalidArgumentException('Overrides require a map of Override by task ID.');
        }

        $ids = array_map(static fn (Task $task): string => $task->id, $registry->all());
        foreach ($overrides as $id => $override) {
            if (!in_array($id, $ids, true) || !$override instanceof Override) {
                throw new InvalidArgumentException('Unknown or invalid override: ' . $id);
            }
        }

        return $overrides;
    }
}
