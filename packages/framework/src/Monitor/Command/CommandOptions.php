<?php

declare(strict_types=1);

namespace Mammu\Monitor\Command;

use InvalidArgumentException;
use Mammu\Monitor\Config;
use Mammu\Monitor\Pruner;

final class CommandOptions {
    public const MAX_RETENTION_DAYS = Pruner::MAX_RAW_DAYS;

    public const MAX_HOURS = 10000;

    public static function retentionDays(Config $config, string $key): int {
        $value = $config->get("retention.{$key}");
        if (is_string($value) && preg_match('/^\d+$/D', $value) === 1) {
            $value = (int) $value;
        }
        if (!is_int($value) || $value < 1) {
            throw new InvalidArgumentException("retention.{$key} must be an integer >= 1");
        }
        if ($value > self::MAX_RETENTION_DAYS) {
            throw new InvalidArgumentException(
                "retention.{$key} must be an integer between 1 and " . self::MAX_RETENTION_DAYS,
            );
        }
        return $value;
    }

    public static function maxHours(mixed $value): int {
        if (is_string($value) && preg_match('/^\d+$/D', $value) === 1) {
            $value = (int) $value;
        }
        if (!is_int($value) || $value < 1) {
            throw new InvalidArgumentException('--max-hours must be an integer >= 1');
        }
        if ($value > self::MAX_HOURS) {
            throw new InvalidArgumentException('--max-hours must be an integer between 1 and ' . self::MAX_HOURS);
        }
        return $value;
    }
}
