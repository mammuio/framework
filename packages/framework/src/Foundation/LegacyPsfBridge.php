<?php

declare(strict_types=1);

namespace Mammu\Foundation;

/**
 * Optional compatibility bridge for legacy consumers calling static PSF config accessors.
 * Delegates exclusively to the active ConfigRepository without maintaining separate state.
 */
final class LegacyPsfBridge {
    private static ?ConfigRepository $repository = null;

    public static function bind(ConfigRepository $repository): void {
        self::$repository = $repository;
    }

    public static function reset(): void {
        self::$repository = null;
    }

    public static function getConfig(): object {
        return (object) (self::$repository?->all() ?? []);
    }

    public static function config(string ...$segments): mixed {
        if (self::$repository === null) {
            return false;
        }

        if ($segments === []) {
            return self::$repository->all();
        }

        return self::$repository->getSegments($segments, false);
    }
}
