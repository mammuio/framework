<?php

declare(strict_types=1);

namespace Mammu\Http;

use InvalidArgumentException;

/**
 * Immutable HTTP response independent of the underlying server SAPI.
 */
final class Response {
    /**
     * @param array<string, string|list<string>> $headers
     */
    public function __construct(
        public readonly string $body = '',
        public readonly int $status = 200,
        public readonly array $headers = [],
    ) {
        if ($status < 100 || $status > 599) {
            throw new InvalidArgumentException('Invalid HTTP status code');
        }
    }

    /**
     * @param array<mixed> $payload
     * @param array<string, string|list<string>> $headers
     */
    public static function json(array $payload, int $status = 200, array $headers = []): self {
        $body = json_encode($payload, JSON_INVALID_UTF8_SUBSTITUTE);
        if ($body === false) {
            return new self('{"message":"Failed to encode response"}', 500, ['Content-Type' => 'application/json']);
        }

        return new self($body, $status, array_merge(['Content-Type' => 'application/json'], $headers));
    }

    public function emit(): void {
        if (!headers_sent()) {
            http_response_code($this->status);
            foreach ($this->headers as $name => $values) {
                foreach ((array) $values as $index => $value) {
                    header(
                        str_replace(["\r", "\n"], '', (string) $name) . ': '
                        . str_replace(["\r", "\n"], '', (string) $value),
                        $index === 0,
                    );
                }
            }
        }

        $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
        $methodUpper = is_string($method) ? strtoupper($method) : 'GET';

        if ($methodUpper !== 'HEAD' && !in_array($this->status, [204, 304], true)) {
            echo $this->body;
        }
    }
}
