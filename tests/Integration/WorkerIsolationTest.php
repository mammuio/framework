<?php

declare(strict_types=1);

use Mammu\Cache\Cache;
use Mammu\Cache\Factory;
use Mammu\Database\ConnectionManager;
use Mammu\Enum\DbDriver;
use Mammu\Foundation\ConfigRepository;
use Mammu\Foundation\Container;
use Mammu\Http\Router;
use Mammu\Monitor\Config as MonitorConfig;
use Mammu\Monitor\Monitor;
use Mammu\Runtime\Application;
use Mammu\Runtime\Execution;
use Tests\Fixtures\Monitor\SpySink;

it('isolates Router::$auth across consecutive Application runs', function (): void {
    $config = ConfigRepository::fromArray(['settings' => ['debug' => false]]);
    $app = new Application($config, new Container());

    $app->run(function (): array {
        Router::$auth = ['userId' => 42, 'role' => 'admin'];

        return ['body' => 'ok', 'status' => 200, 'headers' => []];
    }, static function (): void {});

    $secondAuth = null;
    $app->run(function () use (&$secondAuth): array {
        $secondAuth = Router::$auth;

        return ['body' => 'ok', 'status' => 200, 'headers' => []];
    }, static function (): void {});

    expect($secondAuth)->toBe([])
        ->and(Router::$auth)->toBe([]);
});

it('rolls back uncommitted database transactions in ConnectionManager between worker requests', function (): void {
    $config = ConfigRepository::fromArray([
        'settings' => ['debug' => false],
        'db' => [
            'default' => [
                'driver' => DbDriver::SQLite,
                'database' => ':memory:',
            ],
        ],
    ]);

    $container = new Container();
    $connections = new ConnectionManager($config);
    $connections->getConnection()->exec('CREATE TABLE items (id INTEGER PRIMARY KEY, name TEXT)');
    $container->instance(ConnectionManager::class, $connections);

    $app = new Application($config, $container);

    $app->run(function () use ($connections): array {
        Execution::current()?->registerScopedResettable($connections);
        $conn = $connections->getConnection();
        $conn->beginTransaction();
        $conn->exec("INSERT INTO items (name) VALUES ('leaked')");

        // Intentionally leave transaction open to simulate an early return or uncaught error.
        return ['body' => 'uncommitted', 'status' => 200, 'headers' => []];
    }, static function (): void {});

    $countAfterReset = null;
    $inTransactionAfterReset = null;

    $app->run(function () use ($connections, &$countAfterReset, &$inTransactionAfterReset): array {
        $conn = $connections->getConnection();
        $inTransactionAfterReset = $conn->inTransaction();
        $countAfterReset = (int) $conn->query('SELECT COUNT(*) FROM items')->fetchColumn();

        return ['body' => 'clean', 'status' => 200, 'headers' => []];
    }, static function (): void {});

    expect($inTransactionAfterReset)->toBeFalse()
        ->and($countAfterReset)->toBe(0);
});

it('isolates execution-scoped Cache across worker requests', function (): void {
    $config = ConfigRepository::fromArray([
        'settings' => [
            'debug' => false,
            'cache' => [
                'enabled' => true,
                'driver' => 'array',
                'scope' => 'execution',
                'namespace' => 'mammu.worker.test',
                'defaultTtl' => 60,
                'arrayMaxItems' => 100,
            ],
        ],
    ]);

    $container = new Container();
    $executionCache = Factory::fromConfig($config);
    $container->instance(Cache::class, $executionCache);

    $app = new Application($config, $container);

    $app->run(function () use ($executionCache): array {
        Execution::current()?->registerScopedResettable($executionCache);
        $executionCache->set('request_secret', 'token-123');

        return ['body' => 'ok', 'status' => 200, 'headers' => []];
    }, static function (): void {});

    $leakedValue = null;
    $app->run(function () use ($executionCache, &$leakedValue): array {
        $leakedValue = $executionCache->get('request_secret');

        return ['body' => 'ok', 'status' => 200, 'headers' => []];
    }, static function (): void {});

    expect($leakedValue)->toBeNull();
});

it('isolates Monitor execution state and flushes separate request rows per worker run', function (): void {
    $sink = new SpySink();
    $monitor = new Monitor(
        MonitorConfig::fromArray(['enabled' => true, 'sample' => ['normal' => 1]]),
        [],
        $sink,
        null,
        null,
        null,
        null,
        static function (): void {},
        'testing',
    );

    $app = new Application(new ConfigRepository(), new Container(), null, $monitor);

    $app->run(static function (): array {
        return ['body' => 'first', 'status' => 200, 'headers' => []];
    }, static function (): void {});

    $app->run(static function (): array {
        return ['body' => 'second', 'status' => 201, 'headers' => []];
    }, static function (): void {});

    expect($sink->batches)->toHaveCount(2)
        ->and($sink->batches[0]['requests'][0]['status'] ?? null)->toBe(200)
        ->and($sink->batches[1]['requests'][0]['status'] ?? null)->toBe(201)
        ->and($sink->batches[0]['requests'][0]['request_id'] ?? null)
        ->not->toBe($sink->batches[1]['requests'][0]['request_id'] ?? null)
        ->and($monitor->requestId())->toBeNull();
});

it('restores $_ENV across consecutive Execution runs', function (): void {
    $execution = new Execution();
    $original = $_ENV['MAMMU_TEST_WORKER_VAR'] ?? null;

    $execution->run(function (): void {
        $_ENV['MAMMU_TEST_WORKER_VAR'] = 'req-1';
    });

    expect($_ENV['MAMMU_TEST_WORKER_VAR'] ?? null)->toBe($original);

    $execution->run(function (): void {
        $_ENV['MAMMU_TEST_WORKER_VAR'] = 'req-2';
    });

    expect($_ENV['MAMMU_TEST_WORKER_VAR'] ?? null)->toBe($original);
});
