<?php

declare(strict_types=1);

namespace Mammu\Monitor;

use Throwable;

/**
 * Builds safe labels (`target`) for external calls recorded by the monitor.
 *
 * It never throws and never lets a secret through: HTTP becomes only the
 * lowercase host (no scheme, user:password, port, path, query or fragment;
 * IPv6 without brackets), SMTP becomes the server host and storage becomes
 * `provider/operation`. Empty or invalid input becomes `(invalid)` (for
 * storage, only the invalid part is replaced). The output has at most 191
 * characters (cut without breaking UTF-8).
 *
 * The URL is parsed by hand, in a single pass and without regexes with nested
 * quantifiers, so it does not depend on `parse_url` quirks (relative scheme,
 * `@` in the password, IPv6 brackets) and stays linear.
 */
final class ExternalTarget {
    /** Label used when the input is empty or invalid. */
    public const INVALID = '(invalid)';

    /** Maximum label length (in characters), matching the `target` column. */
    public const MAX_LENGTH = 191;

    /** Bytes read from the URL: the host always appears first, the rest is discarded. */
    private const MAX_INPUT_BYTES = 4096;

    /** Safe label for an HTTP/HTTPS URL: only the host. */
    public static function fromUrl(string $url): string {
        try {
            $host = self::hostFromUrl(substr($url, 0, self::MAX_INPUT_BYTES), strlen($url) > self::MAX_INPUT_BYTES);
        } catch (Throwable) {
            $host = null;
        }
        return self::finish($host);
    }

    /** Safe label for the SMTP server: only the host. */
    public static function smtp(string $host): string {
        try {
            $h = strlen($host) > self::MAX_INPUT_BYTES ? null : self::validHost($host);
        } catch (Throwable) {
            $h = null;
        }
        return self::finish($h);
    }

    /** Safe label for storage: `provider/operation`. */
    public static function storage(string $provider, string $operation): string {
        try {
            // above the ceiling the input is invalid (no silent cut)
            $p = strlen($provider) > self::MAX_INPUT_BYTES ? '' : $provider;
            $o = strlen($operation) > self::MAX_INPUT_BYTES ? '' : $operation;
            $p = ($p !== '' && strspn($p, self::PROVIDER_CHARS) === strlen($p)) ? strtolower($p) : self::INVALID;
            $o = ($o !== '' && strspn($o, self::OPERATION_CHARS) === strlen($o)) ? strtolower($o) : self::INVALID;
            return self::cut($p . '/' . $o);
        } catch (Throwable) {
            return self::INVALID . '/' . self::INVALID;
        }
    }

    private const PROVIDER_CHARS = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789_.-';
    private const OPERATION_CHARS = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789_';
    private const SCHEME_CHARS = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789+.-';

    private static function hostFromUrl(string $url, bool $truncated): ?string {
        if (str_starts_with($url, '//')) {
            $rest = substr($url, 2);
        } else {
            $pos = strpos($url, '://');
            if ($pos === false || $pos === 0) {
                return null;
            }
            $scheme = substr($url, 0, $pos);
            if (strspn($scheme, self::SCHEME_CHARS) !== $pos) {
                return null;
            }
            if (!in_array(strtolower($scheme), ['http', 'https'], true)) {
                return null;
            }
            $rest = substr($url, $pos + 3);
        }

        $authLen = strcspn($rest, '/?#');
        // Authority section that exceeds the cut: the `@` may have been cut
        // and the userinfo would become the host. When in doubt, invalid.
        if ($truncated && $authLen === strlen($rest)) {
            return null;
        }
        $authority = substr($rest, 0, $authLen);
        // `\` is not a terminator: curl (RFC 3986) keeps it in the userinfo,
        // while browsers treat it as `/`. Since they disagree, invalid.
        if (str_contains($authority, '\\')) {
            return null;
        }
        $at = strrpos($authority, '@');
        if ($at !== false) {
            $authority = substr($authority, $at + 1);
        }
        if ($authority === '') {
            return null;
        }

        if ($authority[0] === '[') {
            $end = strpos($authority, ']');
            if ($end === false) {
                return null;
            }
            $tail = substr($authority, $end + 1);
            if ($tail !== '' && !self::validPort($tail)) {
                return null;
            }
            $ip = substr($authority, 1, $end - 1);
            // inside brackets only IPv6 is valid (always with `:`)
            return str_contains($ip, ':') ? self::validHost($ip) : null;
        }

        $colon = strrpos($authority, ':');
        if ($colon !== false) {
            if (!self::validPort(substr($authority, $colon))) {
                return null;
            }
            $authority = substr($authority, 0, $colon);
        }
        return self::validHost($authority);
    }

    /** Accepts `:` or `:digits` (the caller already starts at the `:`). */
    private static function validPort(string $s): bool {
        if ($s === '' || $s[0] !== ':') {
            return false;
        }
        $digits = substr($s, 1);
        return $digits === '' || (strlen($digits) <= 5 && ctype_digit($digits));
    }

    /** Lowercase host without a trailing dot, or null if invalid (control, space, `@`, etc.). */
    private static function validHost(string $host): ?string {
        if ($host === '') {
            return null;
        }
        if (str_contains($host, ':')) {
            // only pure IPv6 may contain `:`
            return filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false ? strtolower($host) : null;
        }
        $host = rtrim($host, '.');
        if ($host === '') {
            return null;
        }
        // Only safe ASCII and UTF-8 bytes (raw IDN); everything else is rejected.
        $len = strlen($host);
        for ($i = 0; $i < $len; $i++) {
            $c = ord($host[$i]);
            $ok = $c >= 0x80
                || ($c >= 0x30 && $c <= 0x39) || ($c >= 0x41 && $c <= 0x5A) || ($c >= 0x61 && $c <= 0x7A)
                || $c === 0x2E || $c === 0x2D || $c === 0x5F;
            if (!$ok) {
                return null;
            }
        }
        if (!mb_check_encoding($host, 'UTF-8') || preg_match('/[\p{Z}\p{C}]/u', $host) === 1) {
            return null;
        }
        return mb_strtolower($host, 'UTF-8');
    }

    private static function finish(?string $host): string {
        return $host === null || $host === '' ? self::INVALID : self::cut($host);
    }

    private static function cut(string $s): string {
        return mb_strlen($s, 'UTF-8') > self::MAX_LENGTH ? mb_substr($s, 0, self::MAX_LENGTH, 'UTF-8') : $s;
    }
}
