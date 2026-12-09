<?php

declare(strict_types=1);

namespace Mammu\Http;

/**
 * Transport boundary for outbound HTTP calls, allowing deterministic tests and custom drivers.
 */
interface HttpTransportInterface {
    /**
     * @param array<string, string> $headers
     * @param array<string, mixed>|string|null $body Multipart arrays are passed through untouched.
     */
    public function send(
        string $method,
        string $url,
        array|string|null $body,
        array $headers,
        int $timeout,
        int $connectTimeout,
    ): RequestResult;
}
