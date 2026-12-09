<?php

declare(strict_types=1);

namespace Mammu\Queue;

use Mammu\Database\PhinxEnvironments;
use Phinx\Config\Config as PhinxConfig;
use Phinx\Migration\Manager;
use RuntimeException;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;

/**
 * Authority explicitly installed on a database separate from origins and targets.
 */
final class OutboxControlInstaller {
    /**
     * @param array<string, mixed> $dbConfigs
     */
    public function __construct(
        private readonly string $database,
        private readonly array $dbConfigs = [],
    ) {
    }

    public function install(): void {
        if (!class_exists(Manager::class)) {
            throw new RuntimeException('Authority installation requires robmorgan/phinx.');
        }

        $dbConfig = is_array($this->dbConfigs[$this->database] ?? null) ? $this->dbConfigs[$this->database] : null;
        Connection::open($dbConfig);

        $environments = PhinxEnvironments::fromDbConfigs(['control' => $dbConfig]);
        if (!isset($environments['control'])) {
            throw new RuntimeException('Incomplete MySQL config for authority.');
        }

        $config = new PhinxConfig([
            'paths' => ['migrations' => [__DIR__ . '/control-migrations']],
            'environments' => [
                'default_migration_table' => 'mammu_queue_outbox_control_migrations',
                'default_environment' => 'control',
                'control' => $environments['control'],
            ],
        ]);

        (new Manager($config, new ArrayInput([]), new NullOutput()))->migrate('control');
    }
}
