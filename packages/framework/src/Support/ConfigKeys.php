<?php

declare(strict_types=1);

namespace Mammu\Support;

/**
 * Normalizes legacy snake_case configuration keys into camelCase.
 * When both spellings are present, camelCase takes precedence.
 */
final class ConfigKeys {
    /** Converts `raw_days` to `rawDays`; leaves any other string unchanged. */
    public static function camelKey(string $key): string {
        if (preg_match('/^[a-z][a-z0-9]*(?:_[a-z0-9]+)+$/', $key) !== 1) {
            return $key;
        }

        return lcfirst(str_replace('_', '', ucwords($key, '_')));
    }

    /**
     * Recursively converts array keys to camelCase.
     * Subtrees listed in `$skip` (by their camelCase key) remain untouched.
     *
     * @param array<mixed> $config
     * @param list<string> $skip
     * @return array<mixed>
     */
    public static function camelize(array $config, array $skip = []): array {
        $result = [];

        // Process existing camelCase keys first so they win over legacy aliases
        foreach ($config as $key => $value) {
            if (is_string($key) && self::camelKey($key) !== $key) {
                continue;
            }
            $result[$key] = self::camelizeValue($key, $value, $skip);
        }

        foreach ($config as $key => $value) {
            if (!is_string($key)) {
                continue;
            }
            $camel = self::camelKey($key);
            if ($camel === $key || array_key_exists($camel, $result)) {
                continue;
            }
            $result[$camel] = self::camelizeValue($camel, $value, $skip);
        }

        return $result;
    }

    /**
     * @param list<string> $skip
     */
    private static function camelizeValue(int|string $key, mixed $value, array $skip): mixed {
        if (!is_array($value) || (is_string($key) && in_array($key, $skip, true))) {
            return $value;
        }

        return self::camelize($value, $skip);
    }
}
