<?php

declare(strict_types=1);

use Mammu\Console\Runner;
use Mammu\Console\StartCommand;
use Mammu\Foundation\ConfigRepository;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

test('start command reports when no services are enabled', function (): void {
    $runner = Runner::fromConfig(new ConfigRepository());
    $output = new BufferedOutput();

    $code = $runner->run(new ArrayInput(['command' => 'start']), $output);

    expect($code)->toBe(Command::SUCCESS)
        ->and($output->fetch())->toContain('No background services are enabled.');
});

test('start command dry-run lists enabled services and respects skip flags', function (): void {
    $repository = new ConfigRepository([
        'queue' => [
            'enabled' => true,
            'driver' => 'redis',
            'outbox' => ['enabled' => true],
        ],
        'scheduler' => [
            'enabled' => true,
        ],
    ]);

    $runner = Runner::fromConfig($repository);
    $output = new BufferedOutput();

    $code = $runner->run(new ArrayInput([
        'command' => 'start',
        '--dry-run' => true,
        '--no-relay' => true,
    ]), $output);

    $text = $output->fetch();
    expect($code)->toBe(Command::SUCCESS)
        ->and($text)->toContain('queue:work')
        ->and($text)->not->toContain('queue:outbox:relay')
        ->and($text)->toContain('scheduler:work');
});

test('start command rejects invalid poll-interval before starting processes', function (): void {
    $runner = Runner::fromConfig(new ConfigRepository());
    $output = new BufferedOutput();

    $code = $runner->run(new ArrayInput([
        'command' => 'start',
        '--poll-interval' => '10',
    ]), $output);

    expect($code)->toBe(Command::FAILURE)
        ->and($output->fetch())->toContain('Command failed (InvalidArgumentException).');
});

test('start command skips queue:work when driver is sync', function (): void {
    $command = new StartCommand(new ConfigRepository([
        'queue' => ['enabled' => true, 'driver' => 'sync'],
        'scheduler' => ['enabled' => false],
    ]), '/bin/framework');

    $services = $command->resolveEnabledServices(new ArrayInput([
        '--no-queue' => false,
        '--no-relay' => false,
        '--no-scheduler' => false,
    ], $command->getDefinition()));

    expect($services)->toBe([]);
});
