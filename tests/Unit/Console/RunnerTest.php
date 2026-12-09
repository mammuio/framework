<?php

declare(strict_types=1);

use Mammu\Console\Bootstrap;
use Mammu\Console\Runner;
use Mammu\Foundation\ConfigRepository;
use Mammu\Monitor\Config;
use Mammu\Monitor\Monitor;
use Mammu\Runtime\Execution;
use Mammu\Runtime\ResettableInterface;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\OutputInterface;
use Tests\Fixtures\Monitor\SpySink;

it('runs local diagnostics without exposing configuration or emitting telemetry', function (): void {
    $sink = new SpySink();
    $config = ['settings' => ['monitor' => ['enabled' => true, 'executions' => ['enabled' => true]]],
        'db' => ['default' => ['password' => 'sensitive-password', 'driver' => 'invalid']]];
    $repository = new ConfigRepository($config);
    $runner = Runner::fromConfig($repository, new Monitor(Config::fromRepository($repository), [], $sink));
    foreach (['doctor', 'module:list', 'list'] as $command) {
        $output = new BufferedOutput();
        expect($runner->run(new ArrayInput(['command' => $command]), $output))->toBe(0)
            ->and($output->fetch())->not->toContain('sensitive-password');
    }
    expect($sink->calls)->toBe(0)->and(Execution::current())->toBeNull();
});

it('isolates command runs and finalizes failure telemetry after cleanup', function (): void {
    $sink = new SpySink();
    $monitor = new Monitor(Config::fromArray([
        'enabled' => true, 'executions' => ['enabled' => true], 'sample' => ['normal' => 1],
    ]), [], $sink);
    $runner = new Runner(new Application(), $monitor);
    $command = new class () extends Command implements ResettableInterface {
        public int $count = 0;
        public int $resets = 0;
        public function __construct() {
            parent::__construct('example:run');
        }
        protected function execute(InputInterface $input, OutputInterface $output): int {
            expect(Execution::current())->not->toBeNull();
            expect($this->count++)->toBe(0);
            $_ENV['MAMMU_COMMAND_TEST'] = 'temporary';
            if ($this->resets === 0) {
                throw new RuntimeException('secret-command-data');
            }
            return 0;
        }
        public function reset(): void {
            $this->count = 0;
            $this->resets++;
        }
    };
    $runner->register($command);
    $environment = $_ENV;
    $output = new BufferedOutput();
    expect($runner->run(new ArrayInput(['command' => 'example:run']), $output, 'corr-first'))->toBe(1)
        ->and($output->fetch())->not->toContain('secret-command-data')
        ->and($_ENV)->toBe($environment)
        ->and($command->resets)->toBe(1)
        ->and($sink->batches[0]['executions'][0]['outcome'])->toBe('failure')
        ->and($sink->batches[0]['executions'][0]['correlation_id'])->toBe('corr-first');
    expect($runner->run(new ArrayInput(['command' => 'example:run']), new BufferedOutput()))->toBe(0)
        ->and($sink->batches[1]['executions'][0]['outcome'])->toBe('success')
        ->and($sink->batches[1]['executions'][0]['correlation_id'])->not->toBe('corr-first')
        ->and($monitor->executionId())->toBeNull()
        ->and($command->resets)->toBe(2);
});

it('rejects conflicting aliases and retires a runner after cleanup failure', function (): void {
    $runner = new Runner(new Application());
    $command = new class () extends Command {
        public function __construct() {
            parent::__construct('custom');
            $this->setAliases(['doctor']);
        }
        protected function execute(InputInterface $input, OutputInterface $output): int {
            return 0;
        }
    };
    $runner->register($command);
    expect(fn () => $runner->register(new Command('doctor')))->toThrow(InvalidArgumentException::class);
    $runner->registerResettable(new class () implements ResettableInterface {
        public function reset(): void {
            throw new RuntimeException('cleanup failure');
        }
    });
    expect(fn () => $runner->run(new ArrayInput(['command' => 'custom']), new BufferedOutput()))
        ->toThrow(RuntimeException::class, 'Worker state could not be cleaned up');
    expect(fn () => $runner->run(new ArrayInput(['command' => 'custom']), new BufferedOutput()))
        ->toThrow(LogicException::class);
});

it('loads configuration explicitly and rejects missing selected files', function (): void {
    $root = sys_get_temp_dir() . '/mammu-console-' . bin2hex(random_bytes(8));
    mkdir($root);
    try {
        expect(Bootstrap::configuration($root)->all())->toBe([]);
        file_put_contents($root . '/config.php', '<?php return ["marker" => "consumer"];');
        expect(Bootstrap::configuration($root)->get('marker'))->toBe('consumer')
            ->and(Bootstrap::configuration($root, 'config.php')->get('marker'))->toBe('consumer');
        expect(fn () => Bootstrap::configuration($root, 'missing.php'))->toThrow(RuntimeException::class);
    } finally {
        unlink($root . '/config.php');
        rmdir($root);
    }
});


it('resolves command abbreviations for telemetry and keeps help outside command scopes', function (): void {
    $sink = new SpySink();
    $monitor = new Monitor(Config::fromArray([
        'enabled' => true, 'executions' => ['enabled' => true], 'sample' => ['normal' => 1],
    ]), [], $sink);
    $runner = new Runner(new Application(), $monitor);
    $runner->register(new class () extends Command {
        public function __construct() {
            parent::__construct('application:example');
        }
        protected function execute(InputInterface $input, OutputInterface $output): int {
            return 0;
        }
    });
    expect($runner->run(new ArrayInput(['command' => 'application:ex']), new BufferedOutput()))->toBe(0)
        ->and($sink->batches[0]['executions'][0]['name'])->toBe('application:example');
    expect($runner->run(new ArrayInput(['command' => 'application:example', '--help' => true]), new BufferedOutput()))
        ->toBe(0)->and($sink->calls)->toBe(1);
});
