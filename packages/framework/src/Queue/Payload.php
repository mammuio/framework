<?php

declare(strict_types=1);

namespace Mammu\Queue;

use InvalidArgumentException;
use JsonException;

/**
 * JSON copy with size and depth limits before executing consumer callbacks.
 */
final class Payload {
    /**
     * @param array<string, mixed> $payload
     *
     * @return array<string, mixed>
     */
    public static function copy(array $payload, int $maxBytes): array {
        $nodes = 0;
        $bytes = 0;
        self::check($payload, 0, $nodes, $bytes, $maxBytes);

        try {
            $json = json_encode($payload, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION, 64);
            if (strlen($json) > $maxBytes) {
                throw new InvalidArgumentException('Payload exceeds maxPayloadBytes.');
            }

            /** @var array<string, mixed> $decoded */
            $decoded = json_decode($json, true, 64, JSON_THROW_ON_ERROR);

            return $decoded;
        } catch (JsonException $e) {
            throw new InvalidArgumentException('Payload must contain only valid JSON data.', 0, $e);
        }
    }

    private static function check(mixed $value, int $depth, int &$nodes, int &$bytes, int $maxBytes): void {
        if (++$nodes > 10000 || $depth > 32) {
            throw new InvalidArgumentException('Payload exceeds depth or element limits.');
        }

        if (is_array($value)) {
            foreach ($value as $key => $item) {
                if (is_string($key)) {
                    $bytes += strlen($key);
                }
                self::check($item, $depth + 1, $nodes, $bytes, $maxBytes);
            }
        } elseif (is_string($value)) {
            $bytes += strlen($value);
        } elseif ($value !== null && !is_bool($value) && !is_int($value) && !is_float($value)) {
            throw new InvalidArgumentException('Payload does not accept objects, resources, or callbacks.');
        }

        if ($bytes > $maxBytes) {
            throw new InvalidArgumentException('Payload exceeds maxPayloadBytes.');
        }
    }
}
