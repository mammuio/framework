<?php

declare(strict_types=1);

use Mammu\Foundation\ConfigRepository;
use Mammu\Foundation\Container;
use Mammu\Http\Response;
use Mammu\Http\Router;
use Mammu\Runtime\Application;

final class SampleApiController {
    #[Router(method: 'GET', path: '/users/{id:int}', version: 1)]
    public function show(string $id): Response {
        return Response::json(['userId' => (int) $id]);
    }
}

it('matches parameterized versioned routes and runs cleanly inside Application', function (): void {
    $routes = [
        [
            'class' => SampleApiController::class,
            'name' => 'show',
            'attributes' => [
                'name' => Router::class,
                'arguments' => [
                    'method' => 'GET',
                    'path' => '/users/{id:int}',
                    'version' => 1,
                ],
            ],
        ],
    ];

    $app = new Application(ConfigRepository::fromArray([]), new Container());
    $captured = null;

    $app->run(function (Application $application) use ($routes): mixed {
        $router = Router::fromRoutes(
            routes: $routes,
            config: $application->config(),
            container: $application->container(),
            method: 'GET',
            requestPath: 'v1/users/42',
        );

        return $router->handle();
    }, function (array $response) use (&$captured): void {
        $captured = $response;
    });

    expect($captured)->not->toBeNull()
        ->and($captured['status'])->toBe(200)
        ->and($captured['body'])->toBe('{"userId":42}');
});

it('returns 404 via ErrorHandler when no route matches', function (): void {
    $app = new Application(ConfigRepository::fromArray(['settings' => ['debug' => false]]), new Container());
    $captured = null;

    $app->run(function (Application $application): mixed {
        $router = Router::fromRoutes(
            routes: [],
            config: $application->config(),
            method: 'GET',
            requestPath: 'missing',
        );

        return $router->handle();
    }, function (array $response) use (&$captured): void {
        $captured = $response;
    });

    expect($captured['status'])->toBe(404)
        ->and($captured['body'])->toBe('{"message":"Route not found."}');
});
