<?php

declare(strict_types=1);

namespace Mammu\Http;

use Mammu\Support\ConfigKeys;

/**
 * Resolves CORS headers from `settings.cors` configuration.
 */
final class Cors {
    /** @var list<string> */
    private const DEFAULT_METHODS = ['GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS'];

    /** @var list<string> */
    private const DEFAULT_HEADERS = ['Content-Type', 'Authorization'];

    /**
     * @param array<string, mixed> $config
     * @return array{headers: array<string, string>, preflight: bool}
     */
    public static function resolve(
        array $config,
        ?string $origin,
        string $method,
        ?string $requestedMethod = null,
    ): array {
        /** @var array<string, mixed> $normalized */
        $normalized = ConfigKeys::camelize($config);
        $none = ['headers' => [], 'preflight' => false];

        if ($origin === null || $origin === '') {
            return $none;
        }

        $origins = $normalized['origins'] ?? [];
        $credentials = !empty($normalized['credentials']);
        $wildcard = $origins === '*' || (is_array($origins) && in_array('*', $origins, true));

        if (!$wildcard && !in_array($origin, (array) $origins, true)) {
            return $none;
        }

        $headers = [];

        if ($wildcard && !$credentials) {
            $headers['Access-Control-Allow-Origin'] = '*';
        } else {
            $headers['Access-Control-Allow-Origin'] = $origin;
            $headers['Vary'] = 'Origin';
        }

        if ($credentials) {
            $headers['Access-Control-Allow-Credentials'] = 'true';
        }

        $expose = self::headerNames($normalized['exposeHeaders'] ?? []);
        if ($expose !== []) {
            $headers['Access-Control-Expose-Headers'] = implode(', ', $expose);
        }

        $preflight = strtoupper($method) === 'OPTIONS' && ($requestedMethod !== null && $requestedMethod !== '');

        if ($preflight) {
            $methods = is_array($normalized['methods'] ?? null) ? $normalized['methods'] : self::DEFAULT_METHODS;
            $allowedHeaders = is_array($normalized['headers'] ?? null) ? $normalized['headers'] : self::DEFAULT_HEADERS;
            $maxAge = is_numeric($normalized['maxAge'] ?? null) ? (int) $normalized['maxAge'] : 600;

            $headers['Access-Control-Allow-Methods'] = implode(', ', array_map('strval', $methods));
            $headers['Access-Control-Allow-Headers'] = implode(', ', array_map('strval', $allowedHeaders));
            $headers['Access-Control-Max-Age'] = (string) $maxAge;
        }

        return ['headers' => $headers, 'preflight' => $preflight];
    }

    /**
     * @param array<string, mixed> $config
     * @return array<string, mixed>
     */
    public static function withExposedHeader(array $config, string $name): array {
        /** @var array<string, mixed> $normalized */
        $normalized = ConfigKeys::camelize($config);
        $expose = isset($normalized['exposeHeaders']) && is_array($normalized['exposeHeaders'])
            ? $normalized['exposeHeaders']
            : [];

        if (!in_array(strtolower($name), array_map('strtolower', self::headerNames($expose)), true)) {
            $expose[] = $name;
        }

        $normalized['exposeHeaders'] = $expose;

        return $normalized;
    }

    /**
     * @return list<string>
     */
    private static function headerNames(mixed $value): array {
        if (!is_array($value)) {
            return [];
        }

        $names = [];
        $seen = [];

        foreach ($value as $item) {
            if (!is_string($item)) {
                continue;
            }
            $trimmed = trim($item);
            $key = strtolower($trimmed);
            if ($trimmed === '' || isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $names[] = $trimmed;
        }

        return $names;
    }
}
