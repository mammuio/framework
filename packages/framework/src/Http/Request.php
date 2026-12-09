<?php

declare(strict_types=1);

namespace Mammu\Http;

use InvalidArgumentException;
use JsonException;
use LogicException;
use Mammu\Enum\HttpBodyEncoded;
use Mammu\Enum\HttpMethod;

/**
 * Fluent outbound HTTP client. The transport is injectable so workers and tests never rely on hidden globals.
 */
final class Request {
    /** Default total call timeout, in seconds (0 = no limit). */
    public const DEFAULT_TIMEOUT = 30;

    /** Default connection timeout, in seconds (0 = no limit). */
    public const DEFAULT_CONNECT_TIMEOUT = 5;

    private ?string $method = null;
    private ?string $url = null;

    /** @var array<string, string> */
    private array $headers = [];

    /** @var array<string, mixed>|string|null */
    private array|string|null $body = null;

    private bool $jsonBody = false;
    private ?int $timeout = null;
    private ?int $connectTimeout = null;

    /** @var (callable(string, string, callable(): RequestResult): RequestResult)|null */
    private $tracker = null;

    /**
     * @param (callable(string, string, callable(): RequestResult): RequestResult)|null $tracker
     */
    public function __construct(
        private readonly HttpTransportInterface $transport = new CurlTransport(),
        ?callable $tracker = null,
    ) {
        $this->tracker = $tracker;
    }

    public static function get(): self {
        return (new self())->method(HttpMethod::GET);
    }

    public static function post(): self {
        return (new self())->method(HttpMethod::POST);
    }

    public static function put(): self {
        return (new self())->method(HttpMethod::PUT);
    }

    public static function delete(): self {
        return (new self())->method(HttpMethod::DELETE);
    }

    public static function create(string|HttpMethod $method): self {
        return (new self())->method($method);
    }

    public function method(string|HttpMethod $method): self {
        $value = strtoupper($method instanceof HttpMethod ? $method->name : trim($method));

        if ($value === '' || preg_match('/^[A-Z]+$/', $value) !== 1) {
            throw new InvalidArgumentException(sprintf('Invalid HTTP method: %s', $value));
        }

        $this->method = $value;

        return $this;
    }

    public function url(string $url): self {
        if (trim($url) === '') {
            throw new InvalidArgumentException('Request URL cannot be empty.');
        }

        $this->url = $url;

        return $this;
    }

    /**
     * Sets the request body. JSON is the default encoding; URL-encoded bodies are appended to the URL.
     *
     * @param array<string, mixed>|string $body
     */
    public function body(array|string $body, ?HttpBodyEncoded $encoded = null): self {
        if ($body === [] || $body === '') {
            return $this;
        }

        if ($encoded === HttpBodyEncoded::URLEncoded) {
            if ($this->url === null) {
                throw new LogicException('A URL must be set before appending a URL-encoded body.');
            }

            $query = is_array($body) ? http_build_query($body) : $body;
            if ($query !== '') {
                $separator = str_contains($this->url, '?') ? '&' : '?';
                $this->url .= $separator . $query;
            }

            return $this;
        }

        if ($encoded === HttpBodyEncoded::Multipart) {
            $this->body = $body;
            $this->jsonBody = false;

            return $this;
        }

        $this->body = json_encode(
            $body,
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE,
        );
        $this->jsonBody = true;

        return $this;
    }

    /**
     * Sets an already encoded body without applying any transformation.
     */
    public function rawBody(string $body, ?string $contentType = null): self {
        if ($body === '') {
            return $this;
        }

        $this->body = $body;
        $this->jsonBody = false;

        if ($contentType !== null && $contentType !== '') {
            $this->headers['Content-Type'] = $contentType;
        }

        return $this;
    }

    /**
     * @param array<string, scalar> $headers
     */
    public function headers(array $headers): self {
        foreach ($headers as $name => $value) {
            $this->headers[$name] = (string) $value;
        }

        return $this;
    }

    /**
     * Sets the total and connection timeouts, in seconds (0 = no limit).
     */
    public function timeout(int $seconds, ?int $connectSeconds = null): self {
        if ($seconds < 0 || ($connectSeconds !== null && $connectSeconds < 0)) {
            throw new InvalidArgumentException('Timeout cannot be negative.');
        }

        $this->timeout = $seconds;
        if ($connectSeconds !== null) {
            $this->connectTimeout = $connectSeconds;
        }

        return $this;
    }

    /**
     * Wraps the transport call for observability. The tracker must return the result it receives.
     *
     * @param callable(string, string, callable(): RequestResult): RequestResult $tracker
     */
    public function track(callable $tracker): self {
        $this->tracker = $tracker;

        return $this;
    }

    public function send(): RequestResult {
        if ($this->method === null) {
            throw new LogicException('HTTP method is not set.');
        }

        if ($this->url === null) {
            throw new LogicException('Request URL is not set.');
        }

        if ($this->jsonBody && !$this->hasHeader('Content-Type')) {
            $this->headers['Content-Type'] = 'application/json';
        }

        $method = $this->method;
        $url = $this->url;
        $timeout = $this->timeout ?? self::DEFAULT_TIMEOUT;
        $connectTimeout = $this->connectTimeout ?? self::DEFAULT_CONNECT_TIMEOUT;
        $transport = $this->transport;

        $execute = function () use ($transport, $method, $url, $timeout, $connectTimeout): RequestResult {
            $result = $transport->send(
                $method,
                $url,
                $this->body,
                $this->headers,
                $timeout,
                $connectTimeout,
            );

            return $this->decode($result);
        };

        $tracker = $this->tracker;

        return $tracker !== null ? $tracker($method, $url, $execute) : $execute();
    }

    private function hasHeader(string $name): bool {
        foreach (array_keys($this->headers) as $header) {
            if (strcasecmp($header, $name) === 0) {
                return true;
            }
        }

        return false;
    }

    private function decode(RequestResult $result): RequestResult {
        $contentType = $result->contentType;

        if (
            $contentType === null
            || !is_string($result->body)
            || !str_contains(strtolower($contentType), 'application/json')
        ) {
            return $result;
        }

        try {
            $decoded = json_decode($result->body, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return $result;
        }

        return new RequestResult($result->code, $result->contentType, $result->timing, $decoded);
    }
}
