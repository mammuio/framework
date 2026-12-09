<?php

declare(strict_types=1);

namespace Mammu\Module;

use InvalidArgumentException;
use LogicException;
use Mammu\Cache\Installer as CacheInstaller;
use Mammu\Events\Config as EventsConfig;
use Mammu\Foundation\ConfigRepository;
use Mammu\Monitor\Config as MonitorConfig;
use Mammu\Monitor\Installer as MonitorInstaller;
use Mammu\Queue\Config as QueueConfig;
use Mammu\Queue\Installer as QueueInstaller;
use Mammu\Scheduler\Config as SchedulerConfig;
use Mammu\Scheduler\Installer as SchedulerInstaller;

/** Explicit allow-list; describing modules never opens service connections. */
final class Registry {
    /** @var array<string, Module> */
    private array $modules = [];

    public static function defaults(ConfigRepository $repository): self {
        $registry = new self();
        $dbConfigs = $repository->get('db', []);
        if (!is_array($dbConfigs)) {
            throw new InvalidArgumentException('db must be an array.');
        }
        $monitor = MonitorConfig::fromRepository($repository);
        $registry->register(new Module(
            'monitor',
            ['httpTelemetry', 'commandTelemetry', 'jobTelemetry', 'schemaInstall'],
            static fn (): bool => $monitor->enabled(),
            static fn (): string => 'Installation requires Phinx; schema not checked. Use monitor:status.',
            static function (?string $environment) use ($monitor, $dbConfigs): void {
                (new MonitorInstaller($monitor, $dbConfigs, $environment))->install();
            },
            ['robmorgan/phinx' => 'Phinx\\Console\\PhinxApplication'],
        ));
        $registry->register(new Module(
            'queue',
            ['sync', 'mysql', 'redis', 'queueControls', 'batches', 'chains', 'schemaInstall', 'processIsolation'],
            static fn (): bool => QueueConfig::fromRepository($repository, false)['enabled'] === true,
            static fn (): string => 'Durable drivers require MySQL or Redis; schema not checked.',
            static function (?string $environment) use ($repository, $dbConfigs): void {
                (new QueueInstaller(QueueConfig::fromRepository($repository, false), $dbConfigs, $environment))->install();
            },
            ['robmorgan/phinx' => 'Phinx\\Console\\PhinxApplication'],
        ));
        $registry->register(new Module(
            'scheduler',
            ['calendar', 'queueDispatch', 'durableOccurrences', 'schemaInstall'],
            static fn (): bool => SchedulerConfig::fromRepository($repository, false)['enabled'] === true,
            static fn (): string => 'Requires MySQL and outbox; durable Queue installed separately; schema not checked.',
            static function (?string $environment) use ($repository, $dbConfigs): void {
                (new SchedulerInstaller(SchedulerConfig::fromRepository($repository, false), $dbConfigs, $environment))->install();
            },
            ['robmorgan/phinx' => 'Phinx\\Console\\PhinxApplication', 'dragonmantank/cron-expression' => 'Cron\\CronExpression'],
        ));
        $registry->register(new Module(
            'events',
            ['typedEvents', 'syncListeners', 'queueListeners', 'transactionalOutbox'],
            static fn (): bool => EventsConfig::enabledFromRepository($repository),
            static fn (): string => 'Sync needs no external service; persistence requires Queue and outbox.',
            static function (?string $environment): void {
                throw new LogicException('Events has no schema; install Queue and the outbox origin explicitly.');
            },
        ));
        $registry->register(new Module(
            'cache',
            ['psr16', 'remember', 'schemaInstall'],
            static fn (): bool => $repository->get('settings.cache.enabled') === true,
            static fn (): string => 'Optional Symfony Cache/Lock; database schema not checked.',
            static function (?string $environment) use ($repository, $dbConfigs): void {
                $database = $environment ?? $repository->get('settings.cache.database', 'default');
                if (!is_string($database)) {
                    throw new InvalidArgumentException('Cache database must be a string.');
                }
                (new CacheInstaller($dbConfigs, $database))->install();
            },
            ['robmorgan/phinx' => 'Phinx\\Console\\PhinxApplication', 'psr/simple-cache' => 'Psr\\SimpleCache\\CacheInterface', 'symfony/cache' => 'Symfony\\Component\\Cache\\Psr16Cache'],
        ));

        return $registry;
    }

    public function register(Module $module): void {
        if (isset($this->modules[$module->name])) {
            throw new InvalidArgumentException('Module already registered: ' . $module->name);
        }
        $this->modules[$module->name] = $module;
    }

    public function get(string $name): Module {
        return $this->modules[$name] ?? throw new InvalidArgumentException('Unknown module: ' . $name);
    }

    /** @return list<array{name: string, enabled: bool, capabilities: list<string>, diagnostic: string}> */
    public function describe(): array {
        return array_map(static fn (Module $module): array => $module->describe(), array_values($this->modules));
    }
}
