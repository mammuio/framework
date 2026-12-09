<?php

declare(strict_types=1);

namespace Mammu\Monitor;

use Throwable;

/**
 * Detects the "missing table" error by message for every supported driver
 * (SQLite, MySQL, PostgreSQL and SQL Server). Used to suggest `monitor:install`.
 */
final class MissingTable {
    private const PATTERN = '/no such table|doesn\'t exist|does not exist|invalid object name|base table or view not found|42S02|42P01/i';

    public const HINT = 'Monitor tables are missing or outdated: run monitor:install.';

    public static function matches(Throwable $e): bool {
        return preg_match(self::PATTERN, $e->getMessage()) === 1;
    }

    /** Suffix (with a leading space) to append to an error message, or an empty string. */
    public static function suffix(Throwable $e): string {
        return self::matches($e) ? ' ' . self::HINT : '';
    }
}
