<?php

declare(strict_types=1);

namespace Mammu\Monitor\Notification\Channels;

use Closure;
use InvalidArgumentException;
use Mammu\Monitor\Notification\Notification;
use Mammu\Monitor\Notification\NotifierInterface;
use RuntimeException;

/**
 * Base of the channels that POST JSON to a URL.
 *
 * Options: `webhookUrl` (required), `timeoutSeconds` (default 3), `headers`
 * (map). A transport failure or a non-2xx status throws an exception WITHOUT
 * the URL in the message (the URL is usually a secret).
 */
abstract class WebhookChannel implements NotifierInterface {
    /** @var Closure(string, string, list<string>, int): ?int */
    private readonly Closure $transport;

    /**
     * @param array<string, mixed> $options
     * @param callable(string, string, list<string>, int): ?int|null $transport test seam
     */
    public function __construct(
        protected readonly array $options = [],
        ?callable $transport = null,
    ) {
        $this->transport = $transport !== null ? Closure::fromCallable($transport) : Transport::post(...);
    }

    /**
     * @return array<string, mixed> channel JSON body
     */
    abstract protected function payload(Notification $notification): array;

    public function notify(Notification $notification): void {
        $url = $this->options['webhookUrl'] ?? null;

        if (!is_string($url) || $url === '') {
            throw new InvalidArgumentException(static::class . ': missing webhookUrl option.');
        }

        $body = json_encode(
            $this->payload($notification),
            JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE,
        );

        if ($body === false) {
            throw new RuntimeException(static::class . ': invalid payload.');
        }

        $headers = ['Content-Type: application/json'];

        foreach ((array) ($this->options['headers'] ?? []) as $name => $value) {
            $headers[] = str_replace(["\r", "\n"], '', $name . ': ' . $value);
        }

        $headers = $this->extraHeaders($body, $headers);
        $status = ($this->transport)(
            $url,
            $body,
            $headers,
            (int) ($this->options['timeoutSeconds'] ?? 3),
        );

        if ($status === null || $status < 200 || $status >= 300) {
            throw new RuntimeException(static::class . ': delivery failed (' . ($status ?? 'no response') . ').');
        }
    }

    /**
     * @param list<string> $headers
     * @return list<string>
     */
    protected function extraHeaders(string $body, array $headers): array {
        return $headers;
    }
}
