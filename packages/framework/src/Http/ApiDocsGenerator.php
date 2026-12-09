<?php

declare(strict_types=1);

namespace Mammu\Http;

/**
 * Builds the API documentation document and renders it as JSON or HTML.
 */
final class ApiDocsGenerator {
    /**
     * @param list<array<string, mixed>> $routes
     */
    public function __construct(
        private readonly array $routes,
        private readonly string $baseUrl = '',
    ) {
    }

    /**
     * @return array{tags: list<string>, requests: list<array<string, mixed>>}
     */
    public function buildDocument(): array {
        $tags = [];
        $requests = [];

        foreach ($this->routes as $route) {
            $args = $this->argumentsOf($route);
            $docs = $args['docs'] ?? null;

            if (!is_array($docs)) {
                continue;
            }

            $tagValue = $docs['category'] ?? $docs['group'] ?? 'General';
            $tag = is_string($tagValue) && $tagValue !== '' ? $tagValue : 'General';

            if (!in_array($tag, $tags, true)) {
                $tags[] = $tag;
            }

            $method = is_string($args['method'] ?? null) ? $args['method'] : '';
            $path = is_string($args['path'] ?? null) ? $args['path'] : '';
            $middlewares = is_array($args['middlewares'] ?? null) ? $args['middlewares'] : [];

            $item = array_merge([
                'method' => $method,
                'uri' => $path,
                'version' => $args['version'] ?? 0,
                'protected' => in_array('authentication', $middlewares, true),
            ], $docs, [
                'tag' => $tag,
                'id' => self::buildRequestId($method, $path),
            ]);

            if (!is_string($item['title'] ?? null) || $item['title'] === '') {
                $item['title'] = is_string($route['name'] ?? null) ? $route['name'] : '';
            }

            $requests[] = $item;
        }

        return ['tags' => $tags, 'requests' => $requests];
    }

    public function toJson(bool $pretty = true): string {
        $flags = JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE;
        if ($pretty) {
            $flags |= JSON_PRETTY_PRINT;
        }

        return json_encode($this->buildDocument(), $flags);
    }

    public function toHtml(): string {
        $document = $this->buildDocument();
        $requests = $document['requests'];
        $tags = $document['tags'];
        $baseUrl = rtrim($this->baseUrl, '/');
        $template = __DIR__ . '/templates/docs.phtml';

        ob_start();
        try {
            require $template;
        } finally {
            $html = (string) ob_get_clean();
        }

        return $html;
    }

    public function respond(?bool $asJson = null): Response {
        if ($asJson === null) {
            $format = $_GET['format'] ?? null;
            $asJson = is_string($format) && strtolower($format) === 'json';
        }

        if ($asJson) {
            return new Response($this->toJson(), 200, ['Content-Type' => 'application/json; charset=utf-8']);
        }

        return new Response($this->toHtml(), 200, ['Content-Type' => 'text/html; charset=utf-8']);
    }

    /**
     * Legacy entry point. Prefer respond() in managed runtimes.
     */
    public function generate(): Response {
        return $this->respond();
    }

    /**
     * @param array<string, mixed> $route
     * @return array<string, mixed>
     */
    private function argumentsOf(array $route): array {
        $attributes = $route['attributes'] ?? null;
        if (!is_array($attributes)) {
            return [];
        }

        $args = $attributes['arguments'] ?? null;

        return is_array($args) ? $args : [];
    }

    private static function buildRequestId(string $method, string $path): string {
        $slug = trim((string) preg_replace('/[^a-z0-9]+/i', '-', $path), '-');
        $methodSlug = strtolower($method);

        return $slug === '' ? $methodSlug : $methodSlug . '-' . $slug;
    }
}
