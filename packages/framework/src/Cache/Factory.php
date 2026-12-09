<?php

declare(strict_types=1);

namespace Mammu\Cache;

use InvalidArgumentException;
use LogicException;
use Mammu\Database\Dialect\DialectFactory;
use Mammu\Database\Dialect\MySqlDialect;
use Mammu\Foundation\ConfigRepository;
use Mammu\Monitor\Monitor;
use PDO;
use Psr\SimpleCache\CacheInterface;
use Redis;
use RuntimeException;
use Symfony\Component\Cache\Adapter\ApcuAdapter;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Adapter\NullAdapter;
use Symfony\Component\Cache\Adapter\RedisAdapter;
use Symfony\Component\Cache\Psr16Cache;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\FlockStore;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Component\Lock\Store\RedisStore;

final class Factory {
    /**
     * Builds a Cache instance from ConfigRepository; dependencies/connections are resolved only when enabled.
     */
    public static function fromConfig(
        ConfigRepository $config,
        ?Monitor $monitor = null,
        ?PDO $pdo = null,
        ?Redis $redis = null,
    ): Cache {
        $cacheConfig = $config->get('settings.cache');
        if (!is_array($cacheConfig) || ($cacheConfig['enabled'] ?? false) === false) {
            throw new LogicException('Cache is disabled; configure settings.cache.enabled = true.');
        }
        if ($cacheConfig['enabled'] !== true) {
            throw new InvalidArgumentException('cache.enabled must be a boolean.');
        }

        $dbConfigs = $config->get('db', []);

        return self::build(
            $cacheConfig,
            $pdo,
            $redis,
            $monitor,
            is_array($dbConfigs) ? $dbConfigs : [],
        );
    }

    /**
     * Explicit composition, also used by tests without altering global configuration.
     *
     * @param array<string, mixed> $config
     * @param array<string, mixed> $dbConfigs
     */
    public static function build(
        array $config,
        ?PDO $pdo = null,
        ?Redis $redis = null,
        ?Monitor $monitor = null,
        array $dbConfigs = [],
    ): Cache {
        if (
            !interface_exists(CacheInterface::class)
            || !class_exists(Psr16Cache::class)
            || !class_exists(LockFactory::class)
        ) {
            throw new RuntimeException(
                'Cache requires symfony/cache:^6.4, symfony/lock:^6.4, and psr/simple-cache:^3.0.',
            );
        }

        $namespace = $config['namespace'] ?? null;
        if (!is_string($namespace) || preg_match('/^[A-Za-z0-9.-]{1,64}$/D', $namespace) !== 1) {
            throw new InvalidArgumentException('cache.namespace requires 1-64 characters: A-Z, a-z, 0-9, dot, or hyphen.');
        }

        $lifetime = $config['defaultTtl'] ?? 0;
        if (!is_int($lifetime) || $lifetime < 0) {
            throw new InvalidArgumentException('cache.defaultTtl must be an integer >= 0.');
        }

        $maxItems = $config['arrayMaxItems'] ?? 1000;
        if (!is_int($maxItems) || $maxItems < 1) {
            throw new InvalidArgumentException('cache.arrayMaxItems must be an integer >= 1.');
        }

        $driver = $config['driver'] ?? 'array';
        $scope = $config['scope'] ?? 'execution';
        if (
            !in_array($scope, ['execution', 'process', 'shared'], true)
            || ($driver === 'array' && $scope === 'shared')
            || (in_array($driver, ['redis', 'database', 'apcu'], true) && $scope !== 'shared')
        ) {
            throw new InvalidArgumentException('Cache scope is incompatible with the selected driver.');
        }

        switch ($driver) {
            case 'null':
                $pool = new NullAdapter();
                $store = new InMemoryStore();
                break;

            case 'array':
                $pool = new ArrayAdapter($lifetime, true, 0, $maxItems);
                $store = new InMemoryStore();
                break;

            case 'apcu':
                if (!ApcuAdapter::isSupported()) {
                    throw new RuntimeException('APCu is unavailable in this SAPI.');
                }
                $pool = new ApcuAdapter($namespace, $lifetime);
                $store = new FlockStore();
                break;

            case 'redis':
                if (!extension_loaded('redis')) {
                    throw new RuntimeException('Redis cache requires ext-redis.');
                }
                if ($redis === null) {
                    $dsn = $config['redisDsn'] ?? null;
                    if (!is_string($dsn)) {
                        throw new InvalidArgumentException('cache.redisDsn is required.');
                    }
                    /** @var Redis $redis */
                    $redis = RedisAdapter::createConnection($dsn, [
                        'class' => Redis::class,
                        'timeout' => 5,
                        'read_timeout' => 5,
                    ]);
                }
                $pool = new RedisAdapter($redis, $namespace, $lifetime);
                $store = new RedisStore($redis);
                break;

            case 'database':
                $database = is_string($config['database'] ?? null) ? $config['database'] : 'default';
                $pdo ??= self::connection($database, $dbConfigs);
                if ($pdo->inTransaction()) {
                    throw new LogicException('Cache requires an operational PDO outside of an active transaction.');
                }
                foreach (Installer::TABLES as $table) {
                    $statement = $pdo->query('SELECT 1 FROM ' . $table . ' WHERE 1 = 0');
                    if ($statement !== false) {
                        $statement->closeCursor();
                    }
                }
                $pool = new DatabaseAdapter($pdo, $namespace, $lifetime, ['db_table' => 'mammu_cache_items']);
                $store = new DatabaseLockStore($pdo, ['db_table' => 'mammu_cache_locks'], 0);
                break;

            default:
                throw new InvalidArgumentException('Unknown cache driver.');
        }

        return new Cache(
            new Psr16Cache($pool),
            new LockFactory($store),
            $namespace,
            $driver === 'array' && $scope === 'execution',
            $monitor,
        );
    }

    /**
     * @param array<string, mixed> $dbConfigs
     */
    public static function connection(string $database, array $dbConfigs = []): PDO {
        $db = $dbConfigs[$database] ?? null;
        if (!is_array($db) || !(DialectFactory::fromConfig($db) instanceof MySqlDialect)) {
            throw new RuntimeException('Database cache supports MySQL >= 8.4.');
        }

        $dialect = DialectFactory::fromConfig($db);
        $username = is_string($db['username'] ?? null)
            ? $db['username']
            : (is_string($db['user'] ?? null) ? $db['user'] : '');
        $password = is_string($db['password'] ?? null)
            ? $db['password']
            : (is_string($db['pass'] ?? null) ? $db['pass'] : '');

        $pdo = new PDO(
            $dialect->buildDsn($db),
            $username,
            $password,
            [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_EMULATE_PREPARES => false,
                PDO::ATTR_PERSISTENT => false,
                PDO::ATTR_TIMEOUT => 5,
            ],
        );

        $statement = $pdo->query('SELECT VERSION()');
        $version = $statement !== false ? (string) $statement->fetchColumn() : '';
        if (stripos($version, 'mariadb') !== false || version_compare($version, '8.4.0', '<')) {
            throw new RuntimeException('Database cache requires MySQL >= 8.4.');
        }

        return $pdo;
    }
}
