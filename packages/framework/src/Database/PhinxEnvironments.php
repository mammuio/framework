<?php

declare(strict_types=1);

namespace Mammu\Database;

use Mammu\Enum\DbDriver;

/**
 * Translates framework `db` configurations into Phinx environment definitions.
 */
final class PhinxEnvironments {
    /**
     * @param array<string|int, mixed> $dbConfigs
     * @return array<string|int, array<string, mixed>>
     */
    public static function fromDbConfigs(array $dbConfigs): array {
        $environments = [];

        foreach ($dbConfigs as $envName => $config) {
            if (!is_array($config)) {
                continue;
            }

            $host = $config['host'] ?? $config['hostname'] ?? null;
            $user = $config['user'] ?? $config['username'] ?? null;
            $pass = $config['pass'] ?? $config['password'] ?? null;
            $driver = $config['driver'] ?? null;
            $database = $config['database'] ?? null;

            if (empty($driver) || empty($database)) {
                continue;
            }

            $adapter = self::adapterFor($driver);

            if ($adapter === 'sqlite') {
                $environments[$envName] = [
                    'adapter' => 'sqlite',
                    'name' => $database,
                    'suffix' => $config['suffix'] ?? '',
                ];
                continue;
            }

            if (empty($host) || empty($user) || !isset($pass)) {
                continue;
            }

            $defaults = match ($adapter) {
                'pgsql' => ['port' => 5432, 'charset' => 'utf8', 'collation' => null],
                'sqlsrv' => ['port' => 1433, 'charset' => 'utf8', 'collation' => null],
                default => ['port' => 3306, 'charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci'],
            };

            $env = [
                'adapter' => $adapter,
                'host' => $host,
                'name' => $database,
                'user' => $user,
                'pass' => $pass,
                'port' => $config['port'] ?? $defaults['port'],
                'charset' => $config['charset'] ?? $defaults['charset'],
            ];

            $collation = $config['collation'] ?? $defaults['collation'];
            if ($collation !== null) {
                $env['collation'] = $collation;
            }

            $environments[$envName] = $env;
        }

        return $environments;
    }

    private static function adapterFor(mixed $driver): string {
        if (!$driver instanceof DbDriver) {
            $driver = DbDriver::tryFrom(is_numeric($driver) ? (int) $driver : 0) ?? DbDriver::MySQL;
        }

        return match ($driver) {
            DbDriver::MySQL => 'mysql',
            DbDriver::SQLServer => 'sqlsrv',
            DbDriver::PostgreSQL => 'pgsql',
            DbDriver::SQLite => 'sqlite',
        };
    }
}
