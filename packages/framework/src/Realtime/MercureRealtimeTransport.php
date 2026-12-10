<?php

declare(strict_types=1);

namespace Mammu\Realtime;

use JsonException;
use Mammu\Http\HttpTransportInterface;
use Throwable;

/**
 * Mercure hub transport supporting authenticated HTTP publishing and runtime-detected native worker publishing.
 */
final class MercureRealtimeTransport implements RealtimeTransportInterface {
    public function __construct(
        private readonly string $hubUrl,
        private readonly string $publisherJwt,
        private readonly HttpTransportInterface $httpTransport,
        private readonly int $timeout = 5,
        private readonly int $connectTimeout = 2,
        private readonly bool $allowNativePublish = true,
    ) {
    }

    public function name(): string {
        return 'mercure';
    }

    public function capabilities(): RealtimeCapabilities {
        return new RealtimeCapabilities(
            supportsPublicChannels: true,
            supportsPrivateChannels: true,
            supportsMultiTopicPublish: true,
            supportsPresence: false,
            supportsClientEvents: false,
            supportsReplay: true,
            supportsNativeWorkerPublish: $this->isNativePublishAvailable(),
        );
    }

    public function publish(RealtimeMessage $message): PublishResult {
        if ($message->topics === []) {
            throw RealtimeException::invalidPayload('At least one topic is required.');
        }

        $messageId = $message->id ?? 'mrc-' . bin2hex(random_bytes(8));

        try {
            // SSE does not carry the topic on the wire: the envelope names it, so clients route by `channel`
            // (first topic) as they did with the Pusher envelope.
            $payload = json_encode([
                'event' => $message->event,
                'channel' => $message->topics[0],
                'topics' => $message->topics,
                'data' => $message->data,
            ], JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw RealtimeException::invalidPayload('Unable to encode Mercure payload as JSON.');
        }

        if ($this->isNativePublishAvailable()) {
            return $this->publishNative($message, $payload, $messageId);
        }

        return $this->publishHttp($message, $payload, $messageId);
    }

    private function isNativePublishAvailable(): bool {
        return $this->allowNativePublish
            && PHP_SAPI !== 'cli'
            && function_exists('mercure_publish');
    }

    private function publishNative(RealtimeMessage $message, string $payload, string $messageId): PublishResult {
        try {
            /** @var callable(array<int, string>, string, bool, string|null, string|null, int|null): mixed $fn */
            $fn = 'mercure_publish';
            $fn(
                $message->topics,
                $payload,
                $message->private,
                $messageId,
                $message->type,
                $message->retryMs,
            );
        } catch (Throwable $exception) {
            throw RealtimeException::hubUnavailable($this->name(), $exception->getMessage(), $exception);
        }

        return new PublishResult(
            accepted: true,
            driver: $this->name(),
            topics: $message->topics,
            messageId: $messageId,
            transportMode: 'native',
        );
    }

    private function publishHttp(RealtimeMessage $message, string $payload, string $messageId): PublishResult {
        $pairs = [];
        foreach ($message->topics as $topic) {
            $pairs[] = 'topic=' . rawurlencode($topic);
        }
        $pairs[] = 'data=' . rawurlencode($payload);
        $pairs[] = 'id=' . rawurlencode($messageId);

        if ($message->private) {
            $pairs[] = 'private=on';
        }
        if ($message->type !== null && $message->type !== '') {
            $pairs[] = 'type=' . rawurlencode($message->type);
        }
        if ($message->retryMs !== null) {
            $pairs[] = 'retry=' . $message->retryMs;
        }

        $body = implode('&', $pairs);

        try {
            $result = $this->httpTransport->send(
                'POST',
                $this->hubUrl,
                $body,
                [
                    'Authorization' => 'Bearer ' . $this->publisherJwt,
                    'Content-Type' => 'application/x-www-form-urlencoded',
                ],
                $this->timeout,
                $this->connectTimeout,
            );
        } catch (Throwable $exception) {
            throw RealtimeException::hubUnavailable($this->name(), $exception->getMessage(), $exception);
        }

        if (!$result->successful()) {
            throw RealtimeException::hubUnavailable(
                $this->name(),
                sprintf('HTTP %d from Mercure hub.', $result->code),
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
