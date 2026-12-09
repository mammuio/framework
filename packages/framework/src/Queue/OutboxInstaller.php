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
 * Explicit installation on the origin database, independent of the operational database.
 */
final class OutboxInstaller {
    /**
     * @param array<string, mixed> $dbConfigs
     */
    public function __construct(
        private readonly array $dbConfigs = [],
        private readonly string $database = 'default',
    ) {
    }

    public function install(): void {
        if (!class_exists(Manager::class)) {
            throw new RuntimeException('Outbox installation requires robmorgan/phinx.');
        }

        $dbConfig = is_array($this->dbConfigs[$this->database] ?? null) ? $this->dbConfigs[$this->database] : null;
        Connection::open($dbConfig);

        $environments = PhinxEnvironments::fromDbConfigs(['source' => $dbConfig]);
        if (!isset($environments['source'])) {
            throw new RuntimeException('Incomplete MySQL config for Phinx.');
        }

        $config = new PhinxConfig([
            'paths' => ['migrations' => [__DIR__ . '/outbox-migrations']],
            'environments' => [
                'default_migration_table' => 'mammu_queue_outbox_migrations',
                'default_environment' => 'source',
                'source' => $environments['source'],
            ],
        ]);

        (new Manager($config, new ArrayInput([]), new NullOutput()))->migrate('source');
    }
}
