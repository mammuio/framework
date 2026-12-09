<?php

declare(strict_types=1);

namespace Mammu\Realtime;

use JsonException;
use Mammu\Http\HttpTransportInterface;
use Throwable;

/**
 * Pusher-compatible HTTP REST API v1 transport (supports Pusher Channels and Soketi).
 */
final class PusherRealtimeTransport implements RealtimeTransportInterface {
    public function __construct(
        private readonly string $appId,
        private readonly string $key,
        private readonly string $secret,
        private readonly string $endpoint,
        private readonly HttpTransportInterface $httpTransport,
        private readonly int $timeout = 5,
        private readonly int $connectTimeout = 2,
    ) {
    }

    public function name(): string {
        return 'pusher';
    }

    public function capabilities(): RealtimeCapabilities {
        return new RealtimeCapabilities(
            supportsPublicChannels: true,
            supportsPrivateChannels: true,
            supportsMultiTopicPublish: true,
            supportsPresence: true,
            supportsClientEvents: true,
            supportsReplay: false,
            supportsNativeWorkerPublish: false,
        );
    }

    public function publish(RealtimeMessage $message): PublishResult {
        if ($message->topics === []) {
            throw RealtimeException::invalidPayload('At least one topic is required.');
        }

        $messageId = $message->id ?? 'psh-' . bin2hex(random_bytes(8));

        try {
            $dataJson = json_encode($message->data, JSON_THROW_ON_ERROR);
            $body = json_encode([
                'name' => $message->event,
                'channels' => $message->topics,
                'data' => $dataJson,
            ], JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw RealtimeException::invalidPayload('Unable to encode Pusher payload as JSON.');
        }

        $path = sprintf('/apps/%s/events', $this->appId);
        $query = [
            'auth_key' => $this->key,
            'auth_timestamp' => (string) time(),
            'auth_version' => '1.0',
            'body_md5' => md5($body),
        ];
        ksort($query);

        $canonicalQuery = http_build_query($query, '', '&', PHP_QUERY_RFC3986);
        $stringToSign = sprintf("POST\n%s\n%s", $path, $canonicalQuery);
        $signature = hash_hmac('sha256', $stringToSign, $this->secret);

        $url = rtrim($this->endpoint, '/') . $path . '?' . $canonicalQuery . '&auth_signature=' . $signature;

        try {
            $result = $this->httpTransport->send(
                'POST',
                $url,
                $body,
                ['Content-Type' => 'application/json'],
                $this->timeout,
                $this->connectTimeout,
            );
        } catch (Throwable $exception) {
            throw RealtimeException::hubUnavailable($this->name(), $exception->getMessage(), $exception);
        }

        if (!$result->successful()) {
            throw RealtimeException::hubUnavailable(
                $this->name(),
                sprintf('HTTP %d from Pusher-compatible hub.', $result->code),
            );
        }

        return new PublishResult(
            accepted: true,
            driver: $this->name(),
            topics: $message->topics,
            messageId: $messageId,
            transportMode: 'http',
            meta: ['status' => $result->code],
        );
    }
}
