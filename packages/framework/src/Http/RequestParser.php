<?php

declare(strict_types=1);

namespace Mammu\Http;

final class RequestParser {
    /**
     * Parses the current HTTP request body into an associative array.
     * Handles application/json (raw body) and form-encoded/multipart ($_POST).
     * Merges $_GET parameters (body takes precedence) and strips the internal _url key.
     *
     * @return array<string, mixed>
     */
    public static function parseBody(?string $rawInput = null): array {
        $data = [];
        $contentType = $_SERVER['CONTENT_TYPE'] ?? $_SERVER['HTTP_CONTENT_TYPE'] ?? null;
        $mediaType = is_string($contentType)
            ? strtolower(trim(explode(';', $contentType)[0]))
            : '';

        if ($mediaType === 'application/json' || str_ends_with($mediaType, '+json')) {
            $data = self::decodeJsonBody($rawInput);
        } elseif ($mediaType !== '') {
            $data = $_POST;

            if ($data === [] && $mediaType === 'application/x-www-form-urlencoded') {
                $raw = $rawInput ?? (string) file_get_contents('php://input');
                parse_str($raw, $data);
            }
        } else {
            $data = self::decodeJsonBody($rawInput);
        }

        /** @var array<string, mixed> $merged */
        $merged = array_merge($_GET, $data);
        unset($merged['_url']);

        return $merged;
    }

    /**
     * Extracts the Bearer token from the Authorization header, or null if absent.
     *
     * @param array<string, string>|null $headers
     */
    public static function extractBearerToken(?array $headers = null): ?string {
        if ($headers === null) {
            $headers = function_exists('apache_request_headers') ? apache_request_headers() : [];
        }

        $normalized = array_change_key_case($headers, CASE_LOWER);
        $authHeader = $normalized['authorization']
            ?? $_SERVER['HTTP_AUTHORIZATION']
            ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION']
            ?? null;

        if (is_string($authHeader) && preg_match('/^Bearer\s+(\S+)\s*$/i', $authHeader, $matches) === 1) {
            return $matches[1];
        }

        return null;
    }

    /**
     * @return array<string|int, mixed>
     */
    private static function decodeJsonBody(?string $rawInput = null): array {
        $raw = $rawInput ?? (string) file_get_contents('php://input');
        if ($raw === '') {
            return [];
        }

        $decoded = json_decode($raw, true);

        return is_array($decoded) ? $decoded : [];
    }
}
