<?php

declare(strict_types=1);

namespace Mammu\Ai;

use Closure;
use JsonException;
use RuntimeException;

/**
 * Single outbound HTTP client for external AI providers: bounded timeouts, bounded response size, retry with backoff
 * on transport errors, 429 and 5xx, and an `offline` switch that makes every call fail before touching the network
 * (tests and CI must never reach a paid API). It carries no provider logic; callers build the request.
 */
final class HttpClient {
    /** @var Closure(string, string, list<string>, string|null, int, int): array{status: int, body: string} */
    private Closure $transport;

    /** @var Closure(int): void */
    private Closure $sleep;

    /**
     * @param (callable(string, string, list<string>, string|null, int, int): array{status: int, body: string})|null $transport
     *        method, url, header lines, body, timeout seconds, max response bytes
     * @param (callable(int): void)|null $sleep receives milliseconds
     */
    public function __construct(
        private readonly bool $offline = false,
        private readonly int $timeoutSeconds = 30,
        private readonly int $maxAttempts = 3,
        private readonly int $backoffMilliseconds = 500,
        private readonly int $maxResponseBytes = 16_777_216,
        ?callable $transport = null,
        ?callable $sleep = null,
    ) {
        $this->transport = Closure::fromCallable($transport ?? self::curl(...));
        $this->sleep = Closure::fromCallable($sleep ?? static function (int $milliseconds): void {
            usleep($milliseconds * 1000);
        });
    }

    /**
     * @param array<string, mixed> $payload
     * @param array<string, string> $headers
     * @return array<string, mixed>
     */
    public function postJson(string $url, array $payload, array $headers = []): array {
        $response = $this->request('POST', $url, json_encode($payload, JSON_THROW_ON_ERROR), $headers + ['Content-Type' => 'application/json']);
        try {
            $decoded = json_decode($response['body'], true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new RuntimeException('Provider returned invalid JSON.', 0, $e);
        }

        return is_array($decoded) ? $decoded : throw new RuntimeException('Provider returned an unexpected JSON value.');
    }

    /**
     * @param array<string, string> $headers
     * @return array{status: int, body: string}
     */
    public function request(string $method, string $url, ?string $body = null, array $headers = []): array {
        if ($this->offline) {
            throw new RuntimeException('External AI calls are disabled in this environment.');
        }
        if (!str_starts_with($url, 'https://')) {
            throw new RuntimeException('Provider URL must use HTTPS.');
        }

        $lines = [];
        foreach ($headers as $name => $value) {
            $lines[] = $name . ': ' . $value;
        }

        $last = new RuntimeException('Provider request failed.');
        $attempts = max(1, $this->maxAttempts);
        for ($attempt = 1; $attempt <= $attempts; $attempt++) {
            try {
                $response = ($this->transport)($method, $url, $lines, $body, $this->timeoutSeconds, $this->maxResponseBytes);
            } catch (RuntimeException $e) {
                // Transport failure (timeout, connection reset, oversized body): worth another attempt.
                $last = $e;
                $response = null;
            }

            if ($response !== null) {
                if ($response['status'] >= 200 && $response['status'] < 300) {
                    return $response;
                }
                $last = new RuntimeException('Provider answered HTTP ' . $response['status'] . '.');
                if ($response['status'] !== 429 && $response['status'] < 500) {
                    throw $last;
                }
            }

            if ($attempt < $attempts) {
                ($this->sleep)($this->backoffMilliseconds * (2 ** ($attempt - 1)));
            }
        }

        throw $last;
    }

    /**
     * @param list<string> $headers
     * @return array{status: int, body: string}
     */
    private static function curl(string $method, string $url, array $headers, ?string $body, int $timeout, int $maxBytes): array {
        $curl = curl_init($url);
        if ($curl === false) {
            throw new RuntimeException('Cannot start HTTP request.');
        }
        $received = '';
        curl_setopt_array($curl, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_POSTFIELDS => $body ?? '',
            CURLOPT_CONNECTTIMEOUT => min(10, $timeout),
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$received, $maxBytes): int {
                $received .= $chunk;

                return strlen($received) > $maxBytes ? 0 : strlen($chunk);
            },
        ]);
        $ok = curl_exec($curl);
        $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        $error = curl_error($curl);
        if ($ok === false) {
            throw new RuntimeException('HTTP transport error: ' . $error);
        }

        return ['status' => $status, 'body' => $received];
    }
}
