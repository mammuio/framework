<?php

declare(strict_types=1);

use Mammu\Http\RouteCacheManager;
use Mammu\Http\Router;
use Mammu\Runtime\Application;

it('bootstraps the default skeleton application and discovers its routes', function (): void {
    $skeletonDir = dirname(__DIR__, 3) . '/skeletons/default';

    /** @var Application $application */
    $application = require $skeletonDir . '/bootstrap.php';

    expect($application)->toBeInstanceOf(Application::class)
        ->and($application->config()->get('environment'))->toBe('dev');

    /** @var list<string> $controllerDirs */
    $controllerDirs = $application->config()->get('settings.controllers', []);
    $routes = (new RouteCacheManager(
        scanDirs: $controllerDirs,
        appEnv: 'dev',
        rootPath: $skeletonDir,
        strategy: '',
    ))->getRoutes();

    $signatures = array_map(
        static function (array $route): string {
            $args = $route['attributes']['arguments'] ?? [];

            return ($args['method'] ?? '') . ' v' . ($args['version'] ?? '') . '/' . ($args['path'] ?? '');
        },
        $routes,
    );

    expect($routes)->toHaveCount(2)
        ->and($signatures)->toContain('GET v1/runtime')
        ->and($signatures)->toContain('POST v1/runtime');
});

it('executes default skeleton routes in both classic and worker-style runs', function (): void {
    $skeletonDir = dirname(__DIR__, 3) . '/skeletons/default';

    /** @var Application $application */
    $application = require $skeletonDir . '/bootstrap.php';

    /** @var list<string> $controllerDirs */
    $controllerDirs = $application->config()->get('settings.controllers', []);
    $routes = (new RouteCacheManager(
        scanDirs: $controllerDirs,
        appEnv: 'dev',
        rootPath: $skeletonDir,
        strategy: '',
    ))->getRoutes();

    // Classic mode
    ob_start();
    $application->run(static function () use ($application, $routes): mixed {
        return Router::fromRoutes(
            routes: $routes,
            config: $application->config(),
            container: $application->container(),
            method: 'GET',
            requestPath: 'v1/runtime',
            monitor: $application->monitor(),
        )->handle();
    });
    $classicOutput = (string) ob_get_clean();
    $classicBody = json_decode($classicOutput, true);

    expect($classicBody['message'] ?? null)->toBe('ok');

    // Repeated runs on the same Application instance (worker-style reuse)
    $workerOutputs = [];
    foreach (['GET', 'POST'] as $method) {
        ob_start();
        $application->run(static function () use ($application, $routes, $method): mixed {
            return Router::fromRoutes(
                routes: $routes,
                config: $application->config(),
                container: $application->container(),
                method: $method,
                requestPath: 'v1/runtime',
                monitor: $application->monitor(),
            )->handle();
        });
        $workerOutputs[] = (string) ob_get_clean();
    }

    expect($workerOutputs)->toHaveCount(2)
        ->and(json_decode($workerOutputs[0], true)['message'] ?? null)->toBe('ok')
        ->and(json_decode($workerOutputs[1], true)['message'] ?? null)->toBe('ok');
});
