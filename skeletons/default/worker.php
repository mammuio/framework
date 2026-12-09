<?php

declare(strict_types=1);

use Mammu\Http\RouteCacheManager;
use Mammu\Http\Router;
use Mammu\Runtime\Application;
use Mammu\Runtime\FrankenPhpRuntime;

/** @var Application $application */
$application = require __DIR__ . '/bootstrap.php';

/** @var list<string> $controllerDirs */
$controllerDirs = $application->config()->get('settings.controllers', [__DIR__ . '/controllers']);
$environment = (string) $application->config()->get('environment', 'dev');

$routes = (new RouteCacheManager(
    scanDirs: $controllerDirs,
    appEnv: $environment,
    rootPath: __DIR__,
))->getRoutes();

$maxRequestsEnv = getenv('MAX_REQUESTS');
$maxRequests = is_string($maxRequestsEnv) && $maxRequestsEnv !== '' ? (int) $maxRequestsEnv : 500;

(new FrankenPhpRuntime())->run(
    $application,
    maxRequests: $maxRequests,
    handler: static function () use ($application, $routes): mixed {
        $_GET['_url'] = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';

        return Router::fromRoutes(
            routes: $routes,
            config: $application->config(),
            container: $application->container(),
            monitor: $application->monitor(),
        )->handle();
    },
);
