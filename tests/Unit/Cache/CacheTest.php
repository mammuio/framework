<?php

declare(strict_types=1);

use Mammu\Cache\Cache;
use Mammu\Cache\DatabaseAdapter;
use Mammu\Cache\DatabaseLockStore;
use Mammu\Cache\Factory;
use Mammu\Foundation\ConfigRepository;
use Symfony\Component\Cache\Exception\InvalidArgumentException as CacheInvalidArgumentException;

it('builds an execution-scoped array cache from ConfigRepository and resets between runs', function (): void {
    $config = new ConfigRepository([
        'settings' => [
            'cache' => [
                'enabled' => true,
                'driver' => 'array',
                'scope' => 'execution',
                'namespace' => 'mammu.test',
                'defaultTtl' => 60,
                'arrayMaxItems' => 100,
            ],
        ],
    ]);

    $cache = Factory::fromConfig($config);
    expect($cache)->toBeInstanceOf(Cache::class);

    expect($cache->set('greeting', 'hello'))->toBeTrue()
        ->and($cache->has('greeting'))->toBeTrue()
        ->and($cache->get('greeting'))->toBe('hello');

    $cache->reset();

    expect($cache->has('greeting'))->toBeFalse()
        ->and($cache->get('greeting', 'fallback'))->toBe('fallback');
});

it('preserves process-scoped array cache across reset', function (): void {
    $cache = Factory::build([
        'driver' => 'array',
        'scope' => 'process',
        'namespace' => 'mammu-process',
    ]);

    $cache->set('k1', 'v1');
    $cache->reset();

    expect($cache->get('k1'))->toBe('v1');
});

it('rejects disabled or invalid cache configurations', function (): void {
    expect(fn () => Factory::fromConfig(new ConfigRepository([])))
        ->toThrow(LogicException::class);

    expect(fn () => Factory::fromConfig(new ConfigRepository([
        'settings' => ['cache' => ['enabled' => 'yes']],
    ])))->toThrow(InvalidArgumentException::class);

    expect(fn () => Factory::build(['namespace' => 'bad namespace!']))
        ->toThrow(InvalidArgumentException::class);

    expect(fn () => Factory::build(['namespace' => 'valid', 'defaultTtl' => -1]))
        ->toThrow(InvalidArgumentException::class);

    expect(fn () => Factory::build(['namespace' => 'valid', 'arrayMaxItems' => 0]))
        ->toThrow(InvalidArgumentException::class);

    expect(fn () => Factory::build(['namespace' => 'valid', 'driver' => 'array', 'scope' => 'shared']))
        ->toThrow(InvalidArgumentException::class);

    expect(fn () => Factory::build(['namespace' => 'valid', 'driver' => 'redis', 'scope' => 'execution']))
        ->toThrow(InvalidArgumentException::class);

    expect(fn () => Factory::build(['namespace' => 'valid', 'driver' => 'unknown', 'scope' => 'execution']))
        ->toThrow(InvalidArgumentException::class);
});

it('supports PSR-16 batch operations and rejects reserved key characters', function (): void {
    $cache = Factory::build([
        'driver' => 'array',
        'scope' => 'execution',
        'namespace' => 'batch.test',
    ]);

    expect($cache->setMultiple(['a' => 1, 'b' => 2, 10 => 'ten']))->toBeTrue()
        ->and($cache->getMultiple(['a', 'b', '10', 'missing'], 'none'))->toBe([
            'a' => 1,
            'b' => 2,
            '10' => 'ten',
            'missing' => 'none',
        ])
        ->and($cache->deleteMultiple(['a', 'b']))->toBeTrue()
        ->and($cache->has('a'))->toBeFalse()
        ->and($cache->has('10'))->toBeTrue();

    expect(fn () => $cache->get(''))->toThrow(CacheInvalidArgumentException::class);
    expect(fn () => $cache->set('bad:key', 'v'))->toThrow(CacheInvalidArgumentException::class);
    expect(fn () => $cache->getMultiple([123]))->toThrow(CacheInvalidArgumentException::class);
});

it('computes and caches values with remember() using lock', function (): void {
    $cache = Factory::build([
        'driver' => 'array',
        'scope' => 'execution',
        'namespace' => 'remember.test',
    ]);

    $calls = 0;
    $producer = static function () use (&$calls): string {
        $calls++;

        return 'computed-' . $calls;
    };

    expect($cache->remember('item', $producer, 60))->toBe('computed-1')
        ->and($cache->remember('item', $producer, 60))->toBe('computed-1')
        ->and($calls)->toBe(1);

    expect(fn () => $cache->remember('x', $producer, 60, 0.5, 1))
        ->toThrow(InvalidArgumentException::class);
});

it('supports database driver with injected PDO and blocks DDL fallback', function (): void {
    $pdo = new PDO('sqlite::memory:');
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->exec('CREATE TABLE mammu_cache_items (item_id TEXT PRIMARY KEY, item_data BLOB NOT NULL, item_lifetime INTEGER, item_time INTEGER NOT NULL)');
    $pdo->exec('CREATE TABLE mammu_cache_locks (key_id TEXT PRIMARY KEY, key_token TEXT NOT NULL, key_expiration INTEGER NOT NULL)');

    $cache = Factory::build([
        'driver' => 'database',
        'scope' => 'shared',
        'namespace' => 'db.test',
    ], $pdo);

    expect($cache->set('db-key', ['ok' => true], 60))->toBeTrue()
        ->and($cache->get('db-key'))->toBe(['ok' => true]);

    $pdo->beginTransaction();
    expect(fn () => Factory::build([
        'driver' => 'database',
        'scope' => 'shared',
        'namespace' => 'db.test',
    ], $pdo))->toThrow(LogicException::class);
    $pdo->rollBack();

    $adapter = new DatabaseAdapter($pdo, 'db.test');
    $lockStore = new DatabaseLockStore($pdo);
    expect(fn () => $adapter->createTable())->toThrow(LogicException::class);
    expect(fn () => $lockStore->createTable())->toThrow(LogicException::class);
});

it('adds, pulls and counts atomically', function (): void {
    $cache = Factory::build(['driver' => 'array', 'scope' => 'execution', 'namespace' => 'atomic.test']);

    expect($cache->add('once', 'a', 60))->toBeTrue()
        ->and($cache->add('once', 'b', 60))->toBeFalse()
        ->and($cache->pull('once'))->toBe('a')
        ->and($cache->pull('once', 'gone'))->toBe('gone');

    expect($cache->increment('hits', 60))->toBe(1)
        ->and($cache->increment('hits', 60))->toBe(2)
        ->and($cache->increment('hits', 60, 3))->toBe(5);

    expect(fn () => $cache->increment('hits', 0))->toThrow(InvalidArgumentException::class);
});

it('invalidates grouped entries by bumping the group version', function (): void {
    $cache = Factory::build(['driver' => 'array', 'scope' => 'execution', 'namespace' => 'version.test']);

    $before = $cache->versioned('paramn', 'all');
    $cache->set($before, 'old');
    $cache->bump('paramn');
    $after = $cache->versioned('paramn', 'all');

    expect($after)->not->toBe($before)
        ->and($cache->get($after, 'miss'))->toBe('miss')
        ->and($cache->versioned('other', 'all'))->toBe('other.v0.all');
});

it('serves the last good copy when the producer fails and stale is enabled', function (): void {
    $cache = Factory::build(['driver' => 'array', 'scope' => 'execution', 'namespace' => 'stale.test']);

    expect($cache->remember('k', static fn (): string => 'good', 60, 30, 5, 600))->toBe('good');
    $cache->delete('k');

    expect($cache->remember('k', static function (): string {
        throw new RuntimeException('db down');
    }, 60, 30, 5, 600))->toBe('good');

    expect(fn () => $cache->remember('none', static function (): string {
        throw new RuntimeException('db down');
    }, 60, 30, 5, 600))->toThrow(RuntimeException::class);
});
