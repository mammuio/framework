<?php

declare(strict_types=1);

namespace Mammu\Queue;

use Mammu\Database\Dialect\DialectFactory;
use Mammu\Database\Dialect\MySqlDialect;
use Mammu\Foundation\ConfigRepository;
use PDO;
use RuntimeException;

/**
 * Dedicated operational PDO: reservations and acks never inherit domain transactions or Connect cleanup.
 */
final class Connection {
    public static function fromRepository(ConfigRepository $repository, ?string $database = null): PDO {
        $queueConfig = Config::fromRepository($repository, false);
        $dbName = $database ?? (is_string($queueConfig['database'] ?? null) ? $queueConfig['database'] : 'default');
        $dbConfigs = $repository->get('db', []);

        return self::open(is_array($dbConfigs) ? ($dbConfigs[$dbName] ?? null) : null);
    }

    /**
     * @param array<string, mixed>|null $dbConfig
     */
    public static function open(?array $dbConfig): PDO {
        if (!is_array($dbConfig) || !(DialectFactory::fromConfig($dbConfig) instanceof MySqlDialect)) {
            throw new RuntimeException('MySQL Queue requires MySQL db config and server >= 8.4.');
        }

        $dialect = DialectFactory::fromConfig($dbConfig);
        $username = is_string($dbConfig['username'] ?? null)
            ? $dbConfig['username']
            : (is_string($dbConfig['user'] ?? null) ? $dbConfig['user'] : '');
        $password = is_string($dbConfig['password'] ?? null)
            ? $dbConfig['password']
            : (is_string($dbConfig['pass'] ?? null) ? $dbConfig['pass'] : '');

        $pdo = new PDO(
            $dialect->buildDsn($dbConfig),
            $username,
            $password,
            [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_TIMEOUT => 5,
                PDO::ATTR_EMULATE_PREPARES => false,
                PDO::ATTR_PERSISTENT => false,
            ],
        );

        self::check($pdo);
        $pdo->exec("SET SESSION time_zone = '+00:00'");
        $pdo->exec('SET SESSION TRANSACTION ISOLATION LEVEL READ COMMITTED');
        $pdo->exec('SET SESSION innodb_lock_wait_timeout = 5');

        return $pdo;
    }

    public static function check(PDO $pdo): void {
        if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'mysql') {
            throw new RuntimeException('Queue requires MySQL >= 8.4 (SQLite/MariaDB not supported).');
        }

        $statement = $pdo->query('SELECT VERSION()');
        $version = $statement !== false ? (string) $statement->fetchColumn() : '';
        if (stripos($version, 'mariadb') !== false || version_compare($version, '8.4.0', '<')) {
            throw new RuntimeException('Queue requires MySQL >= 8.4.');
        }

        $binlog = $pdo->query('SELECT @@global.binlog_format');
        $format = $binlog !== false ? $binlog->fetchColumn() : false;
        if ($format !== 'ROW') {
            throw new RuntimeException('Queue requires binlog_format=ROW.');
        }
    }
}
