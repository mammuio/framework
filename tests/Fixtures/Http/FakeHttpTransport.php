<?php

declare(strict_types=1);

namespace Tests\Fixtures\Http;

use Mammu\Http\HttpTransportInterface;
use Mammu\Http\RequestResult;

final class FakeHttpTransport implements HttpTransportInterface {
    /** @var list<array{method: string, url: string, body: array<string, mixed>|string|null, headers: array<string, string>, timeout: int, connectTimeout: int}> */
    public array $calls = [];

    /** @var (callable(string, string, array<string, mixed>|string|null, array<string, string>, int, int): RequestResult)|null */
    private $handler;

    /**
     * @param (callable(string, string, array<string, mixed>|string|null, array<string, string>, int, int): RequestResult)|null $handler
     */
    public function __construct(?callable $handler = null) {
        $this->handler = $handler;
    }

    public function send(
        string $method,
        string $url,
        array|string|null $body,
        array $headers,
        int $timeout,
        int $connectTimeout,
    ): RequestResult {
        $this->calls[] = [
            'method' => $method,
            'url' => $url,
            'body' => $body,
            'headers' => $headers,
            'timeout' => $timeout,
            'connectTimeout' => $connectTimeout,
        ];

        if ($this->handler !== null) {
            return ($this->handler)($method, $url, $body, $headers, $timeout, $connectTimeout);
        }

        return new RequestResult(200, 'application/json', 0.01, '{"ok":true}');
    }
}
