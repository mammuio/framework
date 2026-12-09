<?php

declare(strict_types=1);

namespace Mammu\Support;

use Mammu\Foundation\ConfigRepository;
use RuntimeException;

final class Jwt {
    private const MIN_SECRET_LENGTH = 16;

    public function __construct(
        private readonly string $secret,
        private readonly bool $requireExp = true,
    ) {
        if (strlen($this->secret) < self::MIN_SECRET_LENGTH) {
            throw new RuntimeException(sprintf(
                'JWT secret must be at least %d characters',
                self::MIN_SECRET_LENGTH,
            ));
        }
    }

    public static function fromConfig(ConfigRepository $config): self {
        $secret = $config->get('jwt.secret');
        if (!is_string($secret) || strlen($secret) < self::MIN_SECRET_LENGTH) {
            throw new RuntimeException(sprintf(
                'JWT: config jwt.secret missing or too short (minimum %d characters)',
                self::MIN_SECRET_LENGTH,
            ));
        }

        $requireExp = $config->get('jwt.requireExp', $config->get('jwt.require_exp', true)) !== false;

        return new self($secret, $requireExp);
    }

    /**
     * @param array<string, mixed> $payload
     */
    public function encode(array $payload): string {
        $headerJson = json_encode(['alg' => 'HS256', 'typ' => 'JWT']);
        $payloadJson = json_encode($payload);

        if ($headerJson === false || $payloadJson === false) {
            throw new RuntimeException('Failed to encode JWT payload');
        }

        $headerPayload = self::base64UrlEncode($headerJson) . '.' . self::base64UrlEncode($payloadJson);
        $signature = hash_hmac('sha256', $headerPayload, $this->secret, true);

        return $headerPayload . '.' . self::base64UrlEncode($signature);
    }

    /**
     * Validates signature, `exp` (required unless disabled), and `nbf`, returning payload or false.
     *
     * @return array<string, mixed>|false
     */
    public function verify(string $token): array|false {
        return $this->decode($token, true);
    }

    /**
     * With `$validate = false`, returns payload without verifying signature or expiration.
     *
     * @return array<string, mixed>|false
     */
    public function decode(string $token, bool $validate = true): array|false {
        $parts = explode('.', $token);
        if (count($parts) !== 3) {
            return false;
        }

        [$headerB64, $payloadB64, $signatureB64] = $parts;

        if ($validate) {
            $expectedSignature = hash_hmac('sha256', $headerB64 . '.' . $payloadB64, $this->secret, true);
            $decodedSignature = self::base64UrlDecode($signatureB64);
            if ($decodedSignature === false || !hash_equals($expectedSignature, $decodedSignature)) {
                return false;
            }
        }

        $decodedPayload = self::base64UrlDecode($payloadB64);
        if ($decodedPayload === false) {
            return false;
        }

        $payload = json_decode($decodedPayload, true);
        if (!is_array($payload)) {
            return false;
        }

        if ($validate) {
            if ($this->requireExp && !isset($payload['exp'])) {
                return false;
            }

            $now = time();
            if (isset($payload['exp']) && (!is_numeric($payload['exp']) || $now > (int) $payload['exp'])) {
                return false;
            }
            if (isset($payload['nbf']) && (!is_numeric($payload['nbf']) || $now < (int) $payload['nbf'])) {
                return false;
            }
        }

        /** @var array<string, mixed> $payload */
        return $payload;
    }

    private static function base64UrlEncode(string $data): string {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }

    private static function base64UrlDecode(string $data): string|false {
        $remainder = strlen($data) % 4;
        if ($remainder > 0) {
            $data .= str_repeat('=', 4 - $remainder);
        }

        return base64_decode(strtr($data, '-_', '+/'), true);
    }
}
