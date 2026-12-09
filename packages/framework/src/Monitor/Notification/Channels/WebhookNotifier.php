<?php

declare(strict_types=1);

namespace Mammu\Monitor\Notification\Channels;

use Mammu\Monitor\Notification\Notification;

/**
 * Generic webhook: POST with `Notification::toArray()` as JSON. With the
 * `secret` option it signs the body (HMAC-SHA256 in
 * `X-Mammu-Signature: sha256=<hex>`).
 */
final class WebhookNotifier extends WebhookChannel {
    /**
     * @return array<string, mixed>
     */
    protected function payload(Notification $notification): array {
        return $notification->toArray();
    }

    /**
     * @param list<string> $headers
     * @return list<string>
     */
    protected function extraHeaders(string $body, array $headers): array {
        $secret = $this->options['secret'] ?? null;

        if (is_string($secret) && $secret !== '') {
            $headers[] = 'X-Mammu-Signature: sha256=' . hash_hmac('sha256', $body, $secret);
        }

        return $headers;
    }
}
