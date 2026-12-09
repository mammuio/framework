<?php

declare(strict_types=1);

namespace Mammu\Queue;

use InvalidArgumentException;
use LogicException;
use Mammu\Foundation\ConfigRepository;

final class Stores {
    public static function fromRepository(ConfigRepository $repository): Store {
        $config = Config::fromRepository($repository);
        $dbConfigs = $repository->get('db', []);

        return self::open($config, is_array($dbConfigs) ? $dbConfigs : []);
    }

    /**
     * @param array<string, mixed> $config
     * @param array<string, mixed> $dbConfigs
     */
    public static function open(array $config, array $dbConfigs = []): Store {
        $normalized = Config::fromArray($config);

        return match ($normalized['driver']) {
            'mysql' => new MySQLStore(Connection::open(
                is_array($dbConfigs[$normalized['database']] ?? null) ? $dbConfigs[$normalized['database']] : null,
            ), $normalized, $dbConfigs),
            'redis' => RedisStore::open($normalized, $dbConfigs),
            default => throw new LogicException('Operation requires durable mysql or redis driver.'),
        };
    }

    public static function policy(string $queue, int $concurrency, int $rate, int $windowSeconds): void {
        Config::queueName($queue);
        if (
            $concurrency < 0
            || $concurrency > 100000
            || $rate < 0
            || $rate > 1000000
            || $windowSeconds < 1
            || $windowSeconds > 86400
        ) {
            throw new InvalidArgumentException('Invalid queue policy; zero disables the respective limit.');
        }
    }
}
