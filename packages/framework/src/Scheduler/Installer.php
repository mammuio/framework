<?php

declare(strict_types=1);

namespace Mammu\Scheduler;

use Mammu\Database\PhinxEnvironments;
use Mammu\Queue\Connection;
use Mammu\Queue\OutboxInstaller;
use Phinx\Config\Config as PhinxConfig;
use Phinx\Migration\Manager;
use RuntimeException;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;

final class Installer {
    /**
     * @param array<string, mixed> $schedulerConfig
     * @param array<string, mixed> $dbConfigs
     */
    public function __construct(
        private readonly array $schedulerConfig = [],
        private readonly array $dbConfigs = [],
        private readonly ?string $database = null,
    ) {
    }

    public function install(): void {
        $config = Config::fromArray($this->schedulerConfig, false);
        $database = $this->database ?? (is_string($config['database'] ?? null) ? $config['database'] : 'default');
        if (!class_exists(Manager::class)) {
            throw new RuntimeException('Scheduler installation requires robmorgan/phinx.');
        }

        $dbConfig = is_array($this->dbConfigs[$database] ?? null) ? $this->dbConfigs[$database] : null;
        Connection::open($dbConfig);

        $environments = PhinxEnvironments::fromDbConfigs(['scheduler' => $dbConfig]);
        if (!isset($environments['scheduler'])) {
            throw new RuntimeException('Incomplete MySQL config for Phinx.');
        }

        // Outbox origin participates in the SAME transaction as occurrences, even with Redis target.
        (new OutboxInstaller($this->dbConfigs, $database))->install();

        $phinxConfig = new PhinxConfig([
            'paths' => ['migrations' => [__DIR__ . '/migrations']],
            'environments' => [
                'default_migration_table' => 'mammu_scheduler_migrations',
                'default_environment' => 'scheduler',
                'scheduler' => $environments['scheduler'],
            ],
        ]);

        (new Manager($phinxConfig, new ArrayInput([]), new NullOutput()))->migrate('scheduler');
    }
}
