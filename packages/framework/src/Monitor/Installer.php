<?php

declare(strict_types=1);

namespace Mammu\Monitor;

use Mammu\Database\Dialect\DialectFactory;
use Mammu\Database\PhinxEnvironments;
use PDO;
use Phinx\Config\Config as PhinxConfig;
use Phinx\Migration\Manager;
use RuntimeException;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;

/** Explicit schema installation service; no request state is retained. */
final class Installer {
    public const MIGRATION_TABLE = MonitorSchema::MIGRATION_TABLE;
    public const ENVIRONMENT = 'monitor';
    public const TABLES = MonitorSchema::TABLES;
    public const EXECUTION_TABLES = MonitorSchema::EXECUTION_TABLES;

    private readonly string $database;

    /** @param array<string, mixed> $dbConfigs */
    public function __construct(
        private readonly Config $config,
        private readonly array $dbConfigs,
        ?string $database = null,
    ) {
        $this->database = $database ?? $config->database();
    }

    public function database(): string {
        return $this->database;
    }

    public static function migrationsPath(): string {
        return __DIR__ . '/migrations';
    }

    /** Runs only Monitor migrations, using a separate migration history table. */
    public function install(): void {
        $dbConfig = $this->dbConfig();

        if (!class_exists(Manager::class)) {
            throw new RuntimeException('Monitor installation requires robmorgan/phinx.');
        }

        $environments = PhinxEnvironments::fromDbConfigs([self::ENVIRONMENT => $dbConfig]);

        if (!isset($environments[self::ENVIRONMENT])) {
            throw new RuntimeException('Incomplete database configuration for Monitor installation.');
        }

        $config = new PhinxConfig([
            'paths' => ['migrations' => [self::migrationsPath()]],
            'environments' => [
                'default_migration_table' => self::MIGRATION_TABLE,
                'default_environment' => self::ENVIRONMENT,
                self::ENVIRONMENT => $environments[self::ENVIRONMENT],
            ],
        ]);
        $manager = new Manager($config, new ArrayInput([]), new NullOutput());
        $manager->migrate(self::ENVIRONMENT);
    }

    public function isInstalled(): bool {
        $dialect = DialectFactory::fromConfig($this->dbConfig());
        $tables = Connection::open($this->config, $this->dbConfigs, $this->database)
            ->query($dialect->listTablesQuery())->fetchAll(PDO::FETCH_COLUMN);
        $tables = array_map('strtolower', array_map('strval', $tables));

        return array_diff(self::TABLES, $tables) === [];
    }

    /** @return array<string, mixed> */
    private function dbConfig(): array {
        $config = $this->dbConfigs[$this->database] ?? null;

        if (!is_array($config)) {
            throw new RuntimeException('Monitor database not found in db configuration.');
        }

        return $config;
    }
}
