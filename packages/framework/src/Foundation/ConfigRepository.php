<?php

declare(strict_types=1);

namespace Mammu\Foundation;

use Mammu\Support\ConfigKeys;
use RuntimeException;

/**
 * Immutable application-scoped configuration repository.
 */
final class ConfigRepository {
    /**
     * @param array<string, mixed> $items
     */
    public function __construct(
        private readonly array $items = [],
    ) {
    }

    /**
     * @param array<string, mixed> $config
     */
    public static function fromArray(array $config): self {
        return new self($config);
    }

    public static function fromFile(string $path): self {
        if (!is_file($path)) {
            throw new RuntimeException(sprintf('Framework configuration file not found: %s', $path));
        }

        $loaded = include $path;

        if (!is_array($loaded)) {
            throw new RuntimeException(sprintf('Configuration file must return an array: %s', $path));
        }

        /** @var array<string, mixed> $loaded */
        return new self($loaded);
    }

    public function get(string $path, mixed $default = null): mixed {
        if ($path === '') {
            return $this->items;
        }

        return $this->getSegments(explode('.', $path), $default);
    }

    /**
     * @param list<string> $segments
     */
    public function getSegments(array $segments, mixed $default = null): mixed {
        $value = $this->items;

        foreach ($segments as $segment) {
            if (!is_array($value) || !array_key_exists($segment, $value)) {
                return $default;
            }

            $value = $value[$segment];
        }

        return $value;
    }

    public function has(string $path): bool {
        if ($path === '') {
            return $this->items !== [];
        }

        $value = $this->items;

        foreach (explode('.', $path) as $segment) {
            if (!is_array($value) || !array_key_exists($segment, $value)) {
                return false;
            }

            $value = $value[$segment];
        }

        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function all(): array {
        return $this->items;
    }

    /**
     * @param list<string> $skip
     * @return array<mixed>
     */
    public function normalized(array $skip = []): array {
        return ConfigKeys::camelize($this->items, $skip);
    }
}
