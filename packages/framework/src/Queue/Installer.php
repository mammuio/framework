<?php

declare(strict_types=1);

namespace Mammu\Queue;

use Mammu\Database\PhinxEnvironments;
use Phinx\Config\Config as PhinxConfig;
use Phinx\Migration\Manager;
use RuntimeException;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;

final class Installer {
    public const TABLES = [
        'mammu_queue_jobs',
        'mammu_queue_attempts',
        'mammu_queue_workers',
        'mammu_queue_outbox_receipts',
        'mammu_queue_controls',
        'mammu_queue_groups',
        'mammu_queue_members',
        'mammu_queue_outbox_binding',
    ];

    public const MIGRATION_TABLE = 'mammu_queue_migrations';

    /**
     * @param array<string, mixed> $queueConfig
     * @param array<string, mixed> $dbConfigs
     */
    public function __construct(
        private readonly array $queueConfig = [],
        private readonly array $dbConfigs = [],
        private readonly ?string $database = null,
    ) {
    }

    public function install(): void {
        $config = Config::fromArray($this->queueConfig, false);
        if ($config['driver'] === 'redis') {
            RedisStore::install($config);

            return;
        }
        if (!class_exists(Manager::class)) {
            throw new RuntimeException('Queue installation requires robmorgan/phinx.');
        }

        $database = $this->database ?? (is_string($config['database'] ?? null) ? $config['database'] : 'default');
        $dbConfig = is_array($this->dbConfigs[$database] ?? null) ? $this->dbConfigs[$database] : null;
        Connection::open($dbConfig); // Validate server before any DDL.

        $environments = PhinxEnvironments::fromDbConfigs(['queue' => $dbConfig]);
        if (!isset($environments['queue'])) {
            throw new RuntimeException('Incomplete MySQL config for Phinx.');
        }

        $phinxConfig = new PhinxConfig([
            'paths' => ['migrations' => [__DIR__ . '/migrations']],
            'environments' => [
                'default_migration_table' => self::MIGRATION_TABLE,
                'default_environment' => 'queue',
                'queue' => $environments['queue'],
            ],
        ]);

        (new Manager($phinxConfig, new ArrayInput([]), new NullOutput()))->migrate('queue');
    }
}
