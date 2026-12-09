<?php

declare(strict_types=1);

use Mammu\Console\Runner;
use Mammu\Enum\DbDriver;
use Mammu\Foundation\ConfigRepository;
use Mammu\Monitor\Command\CommandOptions;
use Mammu\Monitor\Command\RollupReport;
use Mammu\Monitor\Config;
use Mammu\Monitor\Installer;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\OutputInterface;

it('installs and maintains the Monitor schema through the console without enabling it', function (): void {
    $file = tempnam(sys_get_temp_dir(), 'mammu-console-schema-');
    $dbConfigs = ['default' => ['driver' => DbDriver::SQLite, 'database' => $file]];
    $repository = new ConfigRepository(['db' => $dbConfigs]);
    $runner = Runner::fromConfig($repository);
    try {
        foreach (['module:install', 'monitor:install', 'monitor:status', 'monitor:rollup', 'monitor:prune', 'monitor:maintain'] as $name) {
            $arguments = ['command' => $name];
            if ($name === 'module:install') {
                $arguments['module'] = 'monitor';
            }
            $output = new BufferedOutput();
            expect($runner->run(new ArrayInput($arguments), $output))->toBe(0);
            $text = $output->fetch();
            if ($name === 'monitor:status') {
                expect($text)->toContain('Installed: yes', 'Monitor enabled: no');
            }
        }
        expect((new Installer(Config::fromRepository($repository), $dbConfigs))->isInstalled())->toBeTrue()
            ->and($repository->has('settings.monitor.enabled'))->toBeFalse();
    } finally {
        unlink($file);
    }
});

it('validates maintenance options before connecting or writing', function (): void {
    $runner = Runner::fromConfig(new ConfigRepository([
        'settings' => ['monitor' => ['retention' => ['rawDays' => 0]]],
        'db' => ['default' => ['driver' => 'invalid', 'password' => 'do-not-print']],
    ]));
    foreach ([['command' => 'monitor:rollup', '--max-hours' => '0'],
        ['command' => 'monitor:maintain', '--max-hours' => 'invalid'],
        ['command' => 'monitor:prune']] as $arguments) {
        $output = new BufferedOutput();
        expect($runner->run(new ArrayInput($arguments), $output))->toBe(1)
            ->and($output->fetch())->toContain('must be an integer');
    }
    expect(fn () => CommandOptions::maxHours('99999999999999999999999'))->toThrow(InvalidArgumentException::class);
    $output = new BufferedOutput();
    RollupReport::skipped($output, 0);
    expect($output->fetch())->toBe('');
    RollupReport::skipped($output, 2);
    expect($output->fetch())->toContain('Hours skipped: 2', 'integrity violations');
});

it('returns a controlled failure for unknown modules and installation errors', function (): void {
    $runner = Runner::fromConfig(new ConfigRepository());
    foreach (['unknown', 'events', 'monitor'] as $module) {
        $output = new BufferedOutput();
        expect($runner->run(new ArrayInput(['command' => 'module:install', 'module' => $module]), $output))->toBe(1)
            ->and($output->fetch())->toContain('Module installation failed');
    }
});

it('uses repository database configuration for real command telemetry', function (): void {
    $file = tempnam(sys_get_temp_dir(), 'mammu-cli-telemetry-');
    $dbConfigs = ['default' => ['driver' => DbDriver::SQLite, 'database' => $file]];
    $settings = ['enabled' => true, 'executions' => ['enabled' => true], 'sample' => ['normal' => 1]];
    $command = new class () extends Command {
        public function __construct() {
            parent::__construct('example:success');
        }
        protected function execute(
            InputInterface $input,
            OutputInterface $output,
        ): int {
            return 0;
        }
    };
    $repository = new ConfigRepository(['db' => $dbConfigs, 'environment' => 'testing',
        'settings' => ['monitor' => $settings, 'console' => ['commands' => [$command]]]]);
    try {
        (new Installer(Config::fromRepository($repository), $dbConfigs))->install();
        $runner = Runner::fromConfig($repository);
        expect($runner->run(new ArrayInput(['command' => 'example:success']), new BufferedOutput(), 'corr-real'))->toBe(0);
        $pdo = new PDO('sqlite:' . $file);
        $row = $pdo->query('SELECT * FROM mammu_monitor_executions')->fetch(PDO::FETCH_ASSOC);
        expect($row['name'])->toBe('example:success')
            ->and($row['outcome'])->toBe('success')
            ->and($row['correlation_id'])->toBe('corr-real')
            ->and($row['env'])->toBe('testing');
    } finally {
        unlink($file);
    }
});
