<?php

declare(strict_types=1);

namespace Mammu\Realtime;

use JsonException;

/**
 * Generates short-lived HS256 JWTs for Mercure (separating publisher/subscriber claims)
 * and HMAC-SHA256 channel signatures for Pusher-compatible hubs.
 *
 * Two token formats: the legacy `mercure` claim (default) and, when an `audience` is given, the RFC 9068 access token
 * the current hub (FrankenPHP 1.14+ / Mercure with an `issuer` block) requires: `typ: at+jwt`, `iss`, `aud`, `sub`,
 * `client_id`, `jti` and `authorization_details`. The audience must equal the hub's `resource_identifier`.
 */
final class RealtimeJwtService {
    public function __construct(
        private readonly string $secret,
        private readonly int $defaultTtlSeconds = 300,
        private readonly ?string $issuer = null,
        private readonly ?string $audience = null,
    ) {
        if (trim($this->secret) === '') {
            throw RealtimeException::unauthorized('Realtime JWT secret cannot be empty.');
        }
    }

    /**
     * @param array<int, string> $topics
     * @param array<string, mixed> $payloadClaims
     */
    public function createSubscriberToken(
        array $topics,
        ?int $ttlSeconds = null,
        array $payloadClaims = [],
    ): string {
        return $this->encodeMercureJwt(
            mercureClaim: ['subscribe' => array_values($topics)],
            ttlSeconds: $ttlSeconds ?? $this->defaultTtlSeconds,
            extraClaims: $payloadClaims,
        );
    }

    /**
     * @param array<int, string> $topics
     * @param array<string, mixed> $payloadClaims
     */
    public function createPublisherToken(
        array $topics,
        ?int $ttlSeconds = null,
        array $payloadClaims = [],
    ): string {
        return $this->encodeMercureJwt(
            mercureClaim: ['publish' => array_values($topics)],
            ttlSeconds: $ttlSeconds ?? $this->defaultTtlSeconds,
            extraClaims: $payloadClaims,
        );
    }

    /**
     * @param array<string, mixed>|null $channelData
     */
    public function createPusherChannelAuth(
        string $key,
        string $socketId,
        string $channelName,
        ?array $channelData = null,
    ): string {
        if ($channelData !== null) {
            try {
                $encodedData = json_encode($channelData, JSON_THROW_ON_ERROR);
            } catch (JsonException) {
                throw RealtimeException::invalidPayload('Unable to encode Pusher channel data.');
            }
            $stringToSign = $socketId . ':' . $channelName . ':' . $encodedData;
        } else {
            $stringToSign = $socketId . ':' . $channelName;
        }

        $signature = hash_hmac('sha256', $stringToSign, $this->secret);

        return $key . ':' . $signature;
    }

    /**
     * @param array<string, array<int, string>> $mercureClaim
     * @param array<string, mixed> $extraClaims
     */
    private function encodeMercureJwt(array $mercureClaim, int $ttlSeconds, array $extraClaims): string {
        $now = time();
        $ttl = max(1, $ttlSeconds);

        $iss = $this->issuer !== null && $this->issuer !== '' ? ['iss' => $this->issuer] : [];

        if ($this->audience !== null && $this->audience !== '') {
            $details = [];
            foreach ($mercureClaim as $action => $topics) {
                $details[] = [
                    'type' => 'https://mercure.rocks/authorization-detail',
                    'actions' => [$action],
                    'topics' => array_map(static fn (string $topic): array => ['match' => $topic], $topics),
                ];
            }
            $claims = array_merge(
                ['sub' => $this->issuer ?? 'mammu', 'client_id' => $this->issuer ?? 'mammu'],
                $extraClaims,
                $iss,
                ['aud' => $this->audience, 'jti' => bin2hex(random_bytes(16)), 'iat' => $now, 'exp' => $now + $ttl, 'authorization_details' => $details],
            );
            $type = 'at+jwt';
        } else {
            $claims = array_merge($extraClaims, $iss, ['iat' => $now, 'exp' => $now + $ttl, 'mercure' => $mercureClaim]);
            $type = 'JWT';
        }

        try {
            $headerJson = json_encode(['typ' => $type, 'alg' => 'HS256'], JSON_THROW_ON_ERROR);
            $payloadJson = json_encode($claims, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw RealtimeException::invalidPayload('Unable to encode JWT claims.');
        }

        $headerSegment = $this->base64UrlEncode($headerJson);
        $payloadSegment = $this->base64UrlEncode($payloadJson);
        $signature = hash_hmac('sha256', $headerSegment . '.' . $payloadSegment, $this->secret, true);

        return $headerSegment . '.' . $payloadSegment . '.' . $this->base64UrlEncode($signature);
    }

    private function base64UrlEncode(string $data): string {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }
}
