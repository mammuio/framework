<?php

declare(strict_types=1);

namespace Mammu\Support;

use Mammu\Http\CurlTransport;
use Mammu\Http\HttpTransportInterface;
use Mammu\Http\Request;
use RuntimeException;

/**
 * Client IP detection and best-effort geolocation through the ipwho.is service.
 */
final class Ip {
    public const ENDPOINT = 'https://ipwho.is/';

    /**
     * Resolves the client IP from proxy headers, falling back to the remote address.
     */
    public static function getIp(): ?string {
        foreach (['HTTP_CLIENT_IP', 'HTTP_X_FORWARDED_FOR', 'REMOTE_ADDR'] as $key) {
            $value = $_SERVER[$key] ?? null;
            if (!is_string($value) || $value === '') {
                continue;
            }

            $candidate = trim(explode(',', $value)[0]);
            if (filter_var($candidate, FILTER_VALIDATE_IP) !== false) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * @return array<string, mixed>
     */
    public static function getInfo(
        ?string $ip = null,
        ?HttpTransportInterface $transport = null,
        string $endpoint = self::ENDPOINT,
    ): array {
        $framework = $ip === null || $ip === '';
        $candidate = $framework ? (self::getIp() ?? '') : $ip;

        if (in_array($candidate, ['127.0.0.1', '::1'], true)) {
            $candidate = '8.8.8.8';
        }

        if (filter_var($candidate, FILTER_VALIDATE_IP) === false) {
            return self::failure($candidate, $framework);
        }

        try {
            $result = (new Request($transport ?? new CurlTransport()))
                ->method('GET')
                ->url(rtrim($endpoint, '/') . '/' . rawurlencode($candidate))
                ->send();
        } catch (RuntimeException) {
            return self::failure($candidate, $framework);
        }

        $body = $result->body;
        if (!is_array($body) || ($body['success'] ?? false) !== true) {
            return self::failure($candidate, $framework);
        }

        $region = is_array($body['region'] ?? null) ? $body['region'] : [];
        $country = is_array($body['country'] ?? null) ? $body['country'] : [];
        $timezone = is_array($body['timezone'] ?? null) ? $body['timezone'] : [];
        $apiIp = is_scalar($body['ip'] ?? null) ? (string) $body['ip'] : $candidate;

        return [
            'framework' => $framework,
            'ip' => [
                'send' => $candidate,
                'apiFind' => $apiIp,
                'changed' => $candidate !== $apiIp,
            ],
            'geolocation' => [
                'city' => self::scalarOrNull($body['city'] ?? null),
                'region' => [
                    'name' => self::scalarOrNull($body['region'] ?? $region['name'] ?? null),
                    'code' => self::scalarOrNull($body['region_code'] ?? $region['code'] ?? null),
                ],
                'country' => [
                    'name' => self::scalarOrNull($body['country'] ?? $country['name'] ?? null),
                    'code' => self::scalarOrNull($body['country_code'] ?? $country['code'] ?? null),
                ],
                'coordenates' => [
                    'lat' => self::scalarOrNull($body['latitude'] ?? null),
                    'lng' => self::scalarOrNull($body['longitude'] ?? null),
                ],
            ],
            'timezone' => self::scalarOrNull($timezone['id'] ?? null),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function failure(string $ip, bool $framework): array {
        return [
            'framework' => false,
            'ip' => [
                'send' => $ip,
            ],
        ];
    }

    private static function scalarOrNull(mixed $value): mixed {
        return is_scalar($value) ? $value : null;
    }
}
