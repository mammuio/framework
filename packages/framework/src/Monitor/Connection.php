<?php

declare(strict_types=1);

namespace Mammu\Monitor;

use Mammu\Database\Dialect\DialectFactory;
use Mammu\Database\Dialect\SqlServerDialect;
use PDO;
use PDOException;
use RuntimeException;

/**
 * Opens the monitor's dedicated PDO connection.
 *
 * This is a deliberate exception to the shared CRUD path: the monitor
 * connection (a) never inherits application transactions, (b) is not
 * instrumented by the monitor itself (avoiding recursion) and (c) does not
 * trigger the application connection manager's table listing.
 */
final class Connection {
    /**
     * Opens a new PDO connection for `$database` in `$dbConfigs`.
     *
     * @param array<string, mixed> $dbConfigs
     * @throws RuntimeException when the connection key is missing
     * @throws PDOException     on connection failure
     */
    public static function open(Config $config, array $dbConfigs, string $database): PDO {
        if (!isset($dbConfigs[$database]) || !is_array($dbConfigs[$database])) {
            throw new RuntimeException(sprintf("Database '%s' not found in db configuration.", $database));
        }

        $dbConfig = $dbConfigs[$database];
        $username = $dbConfig['username'] ?? $dbConfig['user'] ?? null;
        $password = $dbConfig['password'] ?? $dbConfig['pass'] ?? null;

        [$dsn, $options] = self::parameters($dbConfig, (int) $config->get('connectTimeout'));

        return new PDO($dsn, $username, $password, $options);
    }

    /**
     * Builds the DSN and PDO options for the monitor connection.
     *
     * The short timeout goes into `PDO::ATTR_TIMEOUT`, except on SQL Server:
     * pdo_sqlsrv rejects that attribute, so it becomes `LoginTimeout` in the
     * DSN. Driver extras win when keys collide; ERRMODE is always exceptions.
     *
     * @param array<string, mixed> $dbConfig
     * @return array{0: string, 1: array<int, mixed>}
     */
    public static function parameters(array $dbConfig, int $timeout): array {
        $dialect = DialectFactory::fromConfig($dbConfig);
        $extras = is_array($dbConfig['extras'] ?? null) ? $dbConfig['extras'] : [];
        $dsn = $dialect->buildDsn($dbConfig);

        if ($dialect instanceof SqlServerDialect) {
            $dsn = self::appendLoginTimeout($dsn, $timeout);
            $options = $extras;
        } else {
            $options = $extras + [PDO::ATTR_TIMEOUT => $timeout];
        }

        $options[PDO::ATTR_ERRMODE] = PDO::ERRMODE_EXCEPTION;

        return [$dsn, $options];
    }

    /**
     * Appends `LoginTimeout=<s>` to a sqlsrv DSN when it does not have one.
     */
    public static function appendLoginTimeout(string $dsn, int $timeout): string {
        if (preg_match('/[:;]\s*LoginTimeout\s*=/i', $dsn) === 1) {
            return $dsn;
        }

        return rtrim($dsn, ';') . ';LoginTimeout=' . $timeout;
    }
}
