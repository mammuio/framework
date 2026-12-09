<?php

declare(strict_types=1);

namespace Mammu\Http;

use Attribute;
use Exception;
use Mammu\Enum\HttpStatusCode;
use Mammu\Foundation\ConfigRepository;
use Mammu\Foundation\Container;
use Mammu\Monitor\Monitor;
use Throwable;

#[Attribute(Attribute::TARGET_METHOD)]
class Router {
    /** @var array<string, string> */
    private const PATTERNS = [
        'uuid4' => '/^[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}$/i',
        'int' => '/^\d+$/',
        'string' => '/^[a-zA-Z0-9_@=\-;]+$/',
        'slug' => '/^[a-z0-9-]+$/',
    ];

    /** @var mixed Legacy static auth carrier; prefer reading instance $authContext. */
    public static mixed $auth = [];

    /** @var list<array<string, mixed>> */
    private array $routes = [];

    private ?string $method = null;
    private int $version = 0;

    /** @var list<string> */
    private array $piecesArr = [];

    private int $pieces = 0;

    /** @var array<string, string> */
    private array $fields = [];

    private mixed $authContext = null;

    /** @var callable(array<string, mixed>, array<string, mixed>): void|null */
    private $docsFieldValidator;

    /**
     * @param list<array<string, mixed>> $compiledRoutes
     * @param callable(array<string, mixed>, array<string, mixed>): void|null $docsFieldValidator
     */
    public function __construct(
        array $compiledRoutes = [],
        private readonly ?ConfigRepository $config = null,
        private readonly ?Container $container = null,
        ?callable $docsFieldValidator = null,
        ?string $method = null,
        ?string $requestPath = null,
        private readonly ?Monitor $monitor = null,
    ) {
        $this->docsFieldValidator = $docsFieldValidator;
        $serverMethod = $_SERVER['REQUEST_METHOD'] ?? null;
        $this->method = $method ?? (is_string($serverMethod) ? $serverMethod : null);
        $this->requestPath = $requestPath;
        $this->monitor?->boot($this->method);

        if ($compiledRoutes !== []) {
            $this->routes = $compiledRoutes;
        } elseif ($this->config !== null) {
            $controllers = $this->config->get('settings.controllers', []);
            /** @var list<string> $scanDirs */
            $scanDirs = is_array($controllers) ? array_values(array_map('strval', $controllers)) : (is_string($controllers) && $controllers !== '' ? [$controllers] : []);
            $env = $this->config->get('environment', 'dev');
            $this->routes = (new RouteCacheManager($scanDirs, is_string($env) && $env !== '' ? $env : 'dev'))->getRoutes();
        }
    }

    private ?string $requestPath = null;

    /**
     * @param list<array<string, mixed>> $routes
     * @param callable(array<string, mixed>, array<string, mixed>): void|null $docsFieldValidator
     */
    public static function fromRoutes(
        array $routes,
        ?ConfigRepository $config = null,
        ?Container $container = null,
        ?callable $docsFieldValidator = null,
        ?string $method = null,
        ?string $requestPath = null,
        ?Monitor $monitor = null,
    ): self {
        return new self(
            compiledRoutes: $routes,
            config: $config,
            container: $container,
            docsFieldValidator: $docsFieldValidator,
            method: $method,
            requestPath: $requestPath,
            monitor: $monitor,
        );
    }

    public function auth(): mixed {
        return $this->authContext;
    }

    public function handle(): mixed {
        foreach ($this->monitor?->responseHeaders() ?? [] as $name => $value) {
            if (!headers_sent()) {
                header($name . ': ' . $value);
            }
        }

        $corsConfig = $this->config?->get('settings.cors');
        if (is_array($corsConfig) && $corsConfig !== []) {
            $this->applyCors($corsConfig);
        }

        $docsResponse = $this->docsResponse();
        if ($docsResponse !== null) {
            Http::send($docsResponse);
        }

        return $this->callMethodRoute();
    }

    private function docsResponse(): ?Response {
        $docsConfig = $this->config?->get('settings.docsapi');
        if ($docsConfig === null || $docsConfig === false || $docsConfig === '') {
            return null;
        }

        $path = is_array($docsConfig) ? ($docsConfig['path'] ?? null) : $docsConfig;
        if (!is_string($path) || $this->clearUrl($path) === '') {
            return null;
        }

        if ($this->clearUrl($this->requestUrl()) !== $this->clearUrl($path)) {
            return null;
        }

        if (is_array($docsConfig) && !empty($docsConfig['username'])) {
            Http::requireBasicAuth(
                (string) $docsConfig['username'],
                (string) ($docsConfig['password'] ?? ''),
                'API Documentation',
            );
        }

        $baseUrl = $this->config->get('project.domain', '');
        if (!is_string($baseUrl) || $baseUrl === '') {
            $settingsDomain = $this->config->get('settings.domain', '');
            $baseUrl = is_string($settingsDomain) ? $settingsDomain : '';
        }

        return (new ApiDocsGenerator($this->routes, $baseUrl))->respond();
    }

    private function requestUrl(): string {
        if ($this->requestPath !== null) {
            return $this->requestPath;
        }

        $url = $_GET['_url'] ?? '';

        return is_string($url) ? $url : '';
    }

    /**
     * @return list<string>
     */
    private function splitPath(string $path): array {
        $pieces = [];
        $buffer = '';
        $depth = 0;

        foreach (str_split($this->clearUrl($path)) as $char) {
            if ($char === '{') {
                $depth++;
            } elseif ($char === '}' && $depth > 0) {
                $depth--;
            }

            if ($char === '/' && $depth === 0) {
                $pieces[] = $buffer;
                $buffer = '';
                continue;
            }

            $buffer .= $char;
        }

        $pieces[] = $buffer;

        return $pieces;
    }

    private function resolvePattern(string $expression): string {
        if (isset(self::PATTERNS[$expression])) {
            return self::PATTERNS[$expression];
        }

        if (strlen($expression) > 1 && $expression[0] === '/' && strrpos($expression, '/') > 0) {
            return $expression;
        }

        return '/^(?:' . str_replace('/', '\/', $expression) . ')$/';
    }

    private function clearUrl(string $url): string {
        return trim($url, '/');
    }

    private function callMethodRoute(): mixed {
        $urlFind = $this->clearUrl($this->requestUrl());
        $matchedRoute = $this->findMatchingRoute($urlFind);

        if ($matchedRoute === null) {
            $this->monitor?->route('(unmatched)', (string) $this->method, $this->version);

            throw new Exception('Route not found.', HttpStatusCode::NOT_FOUND->value);
        }

        $routeArgs = is_array($matchedRoute['attributes']['arguments'] ?? null) ? $matchedRoute['attributes']['arguments'] : [];
        $this->monitor?->route(
            (string) ($routeArgs['path'] ?? ''),
            (string) $this->method,
            $this->version,
        );

        $this->executeMiddlewares($matchedRoute);
        $this->fields = $this->extractUrlParameters($matchedRoute, $this->piecesArr);

        return $this->dispatchController($matchedRoute);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function findMatchingRoute(string $url): ?array {
        if (preg_match('#^v(\d+)(?:/(.*))?$#', $url, $versionMatch) === 1) {
            $this->version = (int) $versionMatch[1];
            $url = $this->clearUrl($versionMatch[2] ?? '');
        }

        $this->piecesArr = explode('/', $url);
        $this->pieces = count($this->piecesArr);

        foreach ($this->routes as $route) {
            /** @var array<string, mixed> $args */
            $args = $route['attributes']['arguments'] ?? [];
            $routeMethod = $args['method'] ?? null;
            $routeVersion = $args['version'] ?? null;
            $routePath = (string) ($args['path'] ?? '');

            if (
                $routeMethod === $this->method
                && ($this->version === 0 || $routeVersion === $this->version)
                && !str_contains($routePath, '{')
                && $this->clearUrl($routePath) === $url
            ) {
                return $route;
            }
        }

        foreach ($this->routes as $route) {
            /** @var array<string, mixed> $args */
            $args = $route['attributes']['arguments'] ?? [];
            if (($args['method'] ?? null) !== $this->method) {
                continue;
            }
            if ($this->version !== 0 && ($args['version'] ?? null) !== $this->version) {
                continue;
            }

            $pathPieces = $this->splitPath((string) ($args['path'] ?? ''));
            if (count($pathPieces) !== $this->pieces) {
                continue;
            }

            $isMatch = true;
            for ($i = 0; $i < $this->pieces; $i++) {
                $routePiece = $pathPieces[$i];
                $urlPiece = $this->piecesArr[$i];

                if (str_starts_with($routePiece, '{') && str_ends_with($routePiece, '}')) {
                    $paramParts = explode(':', substr($routePiece, 1, -1), 2);
                    $expression = $paramParts[1] ?? null;
                    if ($expression !== null && $expression !== '' && @preg_match($this->resolvePattern($expression), $urlPiece) !== 1) {
                        $isMatch = false;
                        break;
                    }
                } elseif ($routePiece !== $urlPiece) {
                    $isMatch = false;
                    break;
                }
            }

            if ($isMatch) {
                return $route;
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $route
     */
    private function executeMiddlewares(array $route): void {
        $args = is_array($route['attributes']['arguments'] ?? null) ? $route['attributes']['arguments'] : [];
        $middlewares = is_array($args['middlewares'] ?? null) ? $args['middlewares'] : [];

        if (in_array('authentication', $middlewares, true)) {
            $this->runAuthMiddleware();
        }
    }

    private function runAuthMiddleware(): void {
        $verifyAuth = $this->config?->get('settings.verifyAuth');
        if (!is_array($verifyAuth) || count($verifyAuth) < 2) {
            throw new Exception('Authentication middleware not configured.', HttpStatusCode::UNAUTHORIZED->value);
        }

        /** @var class-string $authClass */
        $authClass = (string) $verifyAuth[0];
        $authMethod = (string) $verifyAuth[1];

        $verifier = $this->container !== null ? $this->container->make($authClass) : new $authClass();
        $callable = [$verifier, $authMethod];

        if (!is_callable($callable)) {
            throw new Exception('Authentication method is not callable.', HttpStatusCode::INTERNAL_SERVER_ERROR->value);
        }

        $result = $callable();
        if ($result === true || is_object($result)) {
            $this->authContext = $result;
            self::$auth = $result;
            $this->monitor?->user($result);

            return;
        }

        $responseData = is_bool($result) ? null : (is_array($result) ? $result : ['msg' => $result]);
        Http::response('Authentication validation failed', $responseData, HttpStatusCode::UNAUTHORIZED);
    }

    /**
     * @param array<string, mixed> $route
     * @param list<string> $urlPieces
     * @return array<string, string>
     */
    private function extractUrlParameters(array $route, array $urlPieces): array {
        $fields = [];
        $args = is_array($route['attributes']['arguments'] ?? null) ? $route['attributes']['arguments'] : [];
        $pathPieces = $this->splitPath((string) ($args['path'] ?? ''));

        foreach ($pathPieces as $key => $piece) {
            if (str_starts_with($piece, '{') && str_ends_with($piece, '}')) {
                $paramName = explode(':', substr($piece, 1, -1))[0];
                $fields[$paramName] = $urlPieces[$key] ?? '';
            }
        }

        return $fields;
    }

    /**
     * @param array<string, mixed> $route
     */
    private function dispatchController(array $route): mixed {
        /** @var class-string $className */
        $className = (string) ($route['class'] ?? '');
        $methodName = (string) ($route['name'] ?? '');

        $controller = $this->container !== null ? $this->container->make($className) : new $className();
        $callable = [$controller, $methodName];

        if (!is_callable($callable)) {
            throw new Exception('Controller or method not found.', HttpStatusCode::NOT_FOUND->value);
        }

        try {
            $args = is_array($route['attributes']['arguments'] ?? null) ? $route['attributes']['arguments'] : [];
            $docs = is_array($args['docs'] ?? null) ? $args['docs'] : [];
            $docsFields = $docs['fields'] ?? null;

            if (is_array($docsFields) && $docsFields !== [] && $this->docsFieldValidator !== null) {
                $bodyData = property_exists($controller, 'data') && is_array($controller->data) ? $controller->data : [];
                ($this->docsFieldValidator)($docsFields, $bodyData);
            }

            return call_user_func_array($callable, $this->fields);
        } catch (HttpResponseException $e) {
            throw $e;
        } catch (Exception $e) {
            $code = $e->getCode();
            if (is_int($code) && $code >= 400 && $code < 500) {
                throw $e;
            }

            $this->monitor?->exception($e);

            throw new Exception('Route execution failed.', HttpStatusCode::INTERNAL_SERVER_ERROR->value, $e);
        } catch (Throwable $e) {
            $this->monitor?->exception($e);

            throw $e;
        }
    }

    /**
     * @param array<string, mixed> $config
     */
    private function applyCors(array $config): void {
        $origin = $_SERVER['HTTP_ORIGIN'] ?? null;
        $requestedMethod = $_SERVER['HTTP_ACCESS_CONTROL_REQUEST_METHOD'] ?? null;

        $cors = Cors::resolve(
            $config,
            is_string($origin) ? $origin : null,
            (string) $this->method,
            is_string($requestedMethod) ? $requestedMethod : null,
        );

        if (!headers_sent()) {
            foreach ($cors['headers'] as $name => $value) {
                header($name . ': ' . $value);
            }
        }

        if ($cors['preflight']) {
            Http::send(new Response('', HttpStatusCode::NO_CONTENT->value));
        }
    }
}
