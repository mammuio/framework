<?php

declare(strict_types=1);

namespace Mammu\Support;

use InvalidArgumentException;

final class Uuid {
    public const UUID_RANDOM = 4;
    public const UUID_V7 = 7;

    /**
     * Generates a time-ordered RFC 9562 UUID v7 string.
     */
    public static function v7(): string {
        $timestampMs = (int) floor(microtime(true) * 1000);
        $bytes = random_bytes(16);

        // 48-bit big-endian Unix timestamp in milliseconds
        $bytes[0] = chr(($timestampMs >> 40) & 0xff);
        $bytes[1] = chr(($timestampMs >> 32) & 0xff);
        $bytes[2] = chr(($timestampMs >> 24) & 0xff);
        $bytes[3] = chr(($timestampMs >> 16) & 0xff);
        $bytes[4] = chr(($timestampMs >> 8) & 0xff);
        $bytes[5] = chr($timestampMs & 0xff);

        // Version 7 (0111) + variant RFC 4122/9562 (10xx)
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x70);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }

    /**
     * Generates an RFC 4122 random UUID v4 string.
     */
    public static function v4(): string {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }

    /**
     * Defaults to time-ordered UUID v7; accepts 4 for legacy v4 generation.
     */
    public static function generate(int|string $version = self::UUID_V7): string {
        return match ((int) $version) {
            self::UUID_V7 => self::v7(),
            self::UUID_RANDOM => self::v4(),
            default => throw new InvalidArgumentException('Only UUID v7 and v4 generation are supported'),
        };
    }

    public static function isV7(string $uuid): bool {
        return preg_match(
            '/^[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i',
            $uuid,
        ) === 1;
    }

    public static function isV4(string $uuid): bool {
        return preg_match(
            '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i',
            $uuid,
        ) === 1;
    }

    public static function isValid(string $uuid): bool {
        return preg_match(
            '/^[0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i',
            $uuid,
        ) === 1;
    }
}
