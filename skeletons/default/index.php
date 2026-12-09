<?php

declare(strict_types=1);

use Mammu\Http\Router;
use Mammu\Runtime\Application;

/** @var Application $application */
$application = require __DIR__ . '/bootstrap.php';

$_GET['_url'] = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';

$application->run(static function () use ($application): mixed {
    $router = new Router(
        config: $application->config(),
        container: $application->container(),
        monitor: $application->monitor(),
    );

    return $router->handle();
});
