<?php

declare(strict_types=1);

namespace Mammu\Database\Dialect;

use InvalidArgumentException;
use Mammu\Enum\DbDriver;

final class DialectFactory {
    public static function make(DbDriver|int $driver): DialectInterface {
        if (is_int($driver)) {
            $driver = DbDriver::tryFrom($driver)
                ?? throw new InvalidArgumentException("Unknown database driver: {$driver}");
        }

        return match ($driver) {
            DbDriver::MySQL => new MySqlDialect(),
            DbDriver::SQLServer => new SqlServerDialect(),
            DbDriver::PostgreSQL => new PostgreSqlDialect(),
            DbDriver::SQLite => new SqliteDialect(),
        };
    }

    /**
     * @param array<string, mixed> $config
     */
    public static function fromConfig(array $config): DialectInterface {
        $driver = !empty($config['driver']) ? $config['driver'] : DbDriver::MySQL;

        if ($driver instanceof DbDriver) {
            return self::make($driver);
        }

        if (is_numeric($driver)) {
            return self::make((int) $driver);
        }

        throw new InvalidArgumentException('Invalid database driver configuration');
    }
}
