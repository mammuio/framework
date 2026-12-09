<?php

declare(strict_types=1);

namespace Mammu\Events;

use InvalidArgumentException;
use LogicException;
use Mammu\Foundation\ConfigRepository;

final class Config {
    public static function enabledFromRepository(ConfigRepository $repository): bool {
        $value = $repository->get('settings.events.enabled');
        if ($value === false || $value === null) {
            return false;
        }
        if (!is_bool($value)) {
            throw new InvalidArgumentException('settings.events.enabled must be a boolean.');
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $config
     */
    public static function enabledFromArray(array $config): bool {
        $value = $config['enabled'] ?? false;
        if (!is_bool($value)) {
            throw new InvalidArgumentException('settings.events.enabled must be a boolean.');
        }

        return $value;
    }

    public static function check(bool $enabled): void {
        if (!$enabled) {
            throw new LogicException('Events is disabled; configure settings.events.enabled = true.');
        }
    }
}
