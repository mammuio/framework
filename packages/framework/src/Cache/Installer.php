<?php

declare(strict_types=1);

namespace Mammu\Cache;

use Mammu\Database\PhinxEnvironments;
use Phinx\Config\Config;
use Phinx\Migration\Manager;
use RuntimeException;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;

final class Installer {
    public const TABLES = ['mammu_cache_items', 'mammu_cache_locks'];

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
            throw new RuntimeException('Cache installation requires robmorgan/phinx.');
        }

        Factory::connection($this->database, $this->dbConfigs);
        $dbConfig = $this->dbConfigs[$this->database] ?? [];
        $environments = PhinxEnvironments::fromDbConfigs(['cache' => $dbConfig]);
        $config = new Config([
            'paths' => ['migrations' => [__DIR__ . '/migrations']],
            'environments' => [
                'default_migration_table' => 'mammu_cache_migrations',
                'default_environment' => 'cache',
                'cache' => $environments['cache'],
            ],
        ]);

        (new Manager($config, new ArrayInput([]), new NullOutput()))->migrate('cache');
    }
}
