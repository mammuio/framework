<?php

declare(strict_types=1);

use Mammu\Foundation\ConfigRepository;
use Mammu\Foundation\Container;
use Mammu\Http\ApiDocsGenerator;
use Mammu\Http\Response;
use Mammu\Http\Router;
use Mammu\Runtime\Application;

final class DocsSampleController {
    #[Router(method: 'GET', path: '/users', version: 1, docs: [
        'category' => 'Users',
        'title' => 'List users',
        'description' => 'Returns every user.',
        'fields' => [
            ['name' => 'page', 'type' => 'int', 'location' => 'urlparam'],
            ['name' => 'name', 'type' => 'string', 'location' => 'body', 'required' => true],
        ],
    ])]
    public function index(): Response {
        return Response::json([]);
    }

    public function verify(): bool {
        return true;
    }
}

/**
 * @return list<array<string, mixed>>
 */
function docsRoutes(): array {
    return [
        [
            'class' => DocsSampleController::class,
            'name' => 'index',
            'attributes' => [
                'name' => Router::class,
                'arguments' => [
                    'method' => 'GET',
                    'path' => '/users',
                    'version' => 1,
                    'middlewares' => ['authentication'],
                    'docs' => [
                        'category' => 'Users',
                        'title' => 'List users',
                        'description' => 'Returns every user.',
                        'fields' => [
                            ['name' => 'page', 'type' => 'int', 'location' => 'urlparam'],
                            ['name' => 'name', 'type' => 'string', 'location' => 'body', 'required' => true],
                        ],
                    ],
                ],
            ],
        ],
        [
            'class' => DocsSampleController::class,
            'name' => 'health',
            'attributes' => [
                'name' => Router::class,
                'arguments' => [
                    'method' => 'GET',
                    'path' => '/health',
                    'version' => 1,
                    'docs' => ['group' => 'General'],
                ],
            ],
        ],
        [
            'class' => DocsSampleController::class,
            'name' => 'hidden',
            'attributes' => [
                'name' => Router::class,
                'arguments' => [
                    'method' => 'POST',
                    'path' => '/hidden',
                    'version' => 1,
                ],
            ],
        ],
    ];
}

it('builds the documentation document grouped by tags', function (): void {
    $document = (new ApiDocsGenerator(docsRoutes(), 'https://api.test'))->buildDocument();

    expect($document['tags'])->toBe(['Users', 'General'])
        ->and($document['requests'])->toHaveCount(2)
        ->and($document['requests'][0])->toMatchArray([
            'method' => 'GET',
            'uri' => '/users',
            'version' => 1,
            'protected' => true,
            'tag' => 'Users',
            'id' => 'get-users',
            'title' => 'List users',
        ])
        ->and($document['requests'][1]['title'])->toBe('health')
        ->and($document['requests'][1]['tag'])->toBe('General');
});

it('exports the document as JSON', function (): void {
    $json = (new ApiDocsGenerator(docsRoutes()))->toJson();
    $decoded = json_decode($json, true, 512, JSON_THROW_ON_ERROR);

    expect($decoded)->toBeArray()
        ->and($decoded['tags'])->toBe(['Users', 'General'])
        ->and($decoded['requests'][0]['id'])->toBe('get-users');

    $compact = (new ApiDocsGenerator(docsRoutes()))->toJson(false);
    expect($compact)->not->toContain("\n");
});

it('renders escaped HTML and the playground base URL', function (): void {
    $routes = docsRoutes();
    $routes[0]['attributes']['arguments']['docs']['title'] = '<script>alert(1)</script>';

    $html = (new ApiDocsGenerator($routes, 'https://api.test/'))->toHtml();

    expect($html)->toContain('API Documentation')
        ->and($html)->toContain('&lt;script&gt;alert(1)&lt;/script&gt;')
        ->and($html)->not->toContain('<script>alert(1)</script>')
        ->and($html)->toContain('value="https://api.test"')
        ->and($html)->toContain('/v1/users')
        ->and($html)->toContain('Body (JSON)');
});

it('responds as HTML or JSON according to the format flag', function (): void {
    $previousGet = $_GET;
    $generator = new ApiDocsGenerator(docsRoutes());

    try {
        $_GET = [];
        $html = $generator->respond();
        expect($html->headers['Content-Type'])->toBe('text/html; charset=utf-8')
            ->and($html->body)->toContain('<!DOCTYPE html>');

        $_GET = ['format' => 'json'];
        $json = $generator->respond();
        expect($json->headers['Content-Type'])->toBe('application/json; charset=utf-8')
            ->and(json_decode($json->body, true))->toBeArray();

        $_GET = ['format' => 'json'];
        $forcedHtml = $generator->respond(false);
        expect($forcedHtml->headers['Content-Type'])->toBe('text/html; charset=utf-8');
    } finally {
        $_GET = $previousGet;
    }
});

it('ignores routes without docs and routes without arguments', function (): void {
    $document = (new ApiDocsGenerator([
        ['name' => 'noArgs'],
        ['attributes' => ['arguments' => []]],
    ]))->buildDocument();

    expect($document)->toBe(['tags' => [], 'requests' => []]);
});

it('serves documented routes through the router', function (): void {
    $previousGet = $_GET;
    $captured = null;

    try {
        $_GET = [];
        $app = new Application(ConfigRepository::fromArray([
            'settings' => ['docsapi' => 'docs'],
            'project' => ['domain' => 'https://api.test'],
        ]), new Container());

        $app->run(function (Application $application) use (&$captured): mixed {
            $router = Router::fromRoutes(
                routes: docsRoutes(),
                config: $application->config(),
                method: 'GET',
                requestPath: 'docs',
            );

            return $router->handle();
        }, function (array $response) use (&$captured): void {
            $captured = $response;
        });
    } finally {
        $_GET = $previousGet;
    }

    expect($captured)->not->toBeNull()
        ->and($captured['status'])->toBe(200)
        ->and($captured['headers']['Content-Type'])->toBe('text/html; charset=utf-8')
        ->and($captured['body'])->toContain('API Documentation')
        ->and($captured['body'])->toContain('List users');
});

it('serves the JSON document through the router', function (): void {
    $previousGet = $_GET;
    $captured = null;

    try {
        $_GET = ['format' => 'json'];
        $app = new Application(ConfigRepository::fromArray(['settings' => ['docsapi' => 'docs']]), new Container());

        $app->run(function (Application $application) use (&$captured): mixed {
            $router = Router::fromRoutes(
                routes: docsRoutes(),
                config: $application->config(),
                method: 'GET',
                requestPath: 'docs',
            );

            return $router->handle();
        }, function (array $response) use (&$captured): void {
            $captured = $response;
        });
    } finally {
        $_GET = $previousGet;
    }

    expect($captured['headers']['Content-Type'])->toBe('application/json; charset=utf-8')
        ->and(json_decode((string) $captured['body'], true)['requests'])->toHaveCount(2);
});

it('protects the documentation route with basic auth when configured', function (): void {
    $previousGet = $_GET;
    $previousServer = $_SERVER;
    $captured = null;

    try {
        $_GET = [];
        unset($_SERVER['PHP_AUTH_USER'], $_SERVER['PHP_AUTH_PW'], $_SERVER['HTTP_AUTHORIZATION'], $_SERVER['REDIRECT_HTTP_AUTHORIZATION']);

        $app = new Application(ConfigRepository::fromArray([
            'settings' => ['docsapi' => ['path' => 'docs', 'username' => 'docs', 'password' => 'secret']],
        ]), new Container());

        $app->run(function (Application $application) use (&$captured): mixed {
            $router = Router::fromRoutes(
                routes: docsRoutes(),
                config: $application->config(),
                method: 'GET',
                requestPath: 'docs',
            );

            return $router->handle();
        }, function (array $response) use (&$captured): void {
            $captured = $response;
        });
    } finally {
        $_GET = $previousGet;
        $_SERVER = $previousServer;
    }

    expect($captured['status'])->toBe(401)
        ->and($captured['headers']['WWW-Authenticate'] ?? '')->toContain('Basic realm="API Documentation"');
});

it('falls back to the normal router flow when docs are not configured', function (): void {
    $app = new Application(ConfigRepository::fromArray([
        'settings' => ['verifyAuth' => [DocsSampleController::class, 'verify']],
    ]), new Container());
    $captured = null;

    $app->run(function (Application $application) use (&$captured): mixed {
        $router = Router::fromRoutes(
            routes: docsRoutes(),
            config: $application->config(),
            method: 'GET',
            requestPath: 'v1/users',
        );

        return $router->handle();
    }, function (array $response) use (&$captured): void {
        $captured = $response;
    });

    expect($captured['status'])->toBe(200)
        ->and($captured['body'])->toBe('[]');
});
