<?php

declare(strict_types=1);

namespace Tests\Unit\Console;

use DateTimeImmutable;
use InvalidArgumentException;
use LogicException;
use Mammu\Console\Runner;
use Mammu\Foundation\ConfigRepository;
use Mammu\Queue\Registry as JobRegistry;
use Mammu\Scheduler\Command\SchedulerCommand;
use Mammu\Scheduler\Registry;
use Mammu\Scheduler\Schedule;
use Mammu\Scheduler\Scheduler;
use Mammu\Scheduler\Task;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Tester\CommandTester;

it('lists and previews configured tasks without connecting to infrastructure', function (): void {
    $registry = new Registry();
    $registry->register(new Task('cleanup', 1, Schedule::once(new DateTimeImmutable('2026-01-01T00:00:00Z')), 'cleanup.run'));
    $repository = new ConfigRepository(['settings' => [
        'scheduler' => ['enabled' => true, 'registry' => static fn (): Registry => $registry],
        'queue' => ['registry' => static fn () => new JobRegistry()],
    ], 'db' => ['default' => ['driver' => 'invalid', 'password' => 'secret']]]);
    $runner = Runner::fromConfig($repository);
    foreach (['scheduler:list', 'scheduler:run'] as $name) {
        $output = new BufferedOutput();
        $options = $name === 'scheduler:run' ? ['--dry-run' => true,
            '--from' => '2025-12-31T23:59:59Z', '--until' => '2026-01-01T00:00:00Z'] : [];
        expect($runner->run(new ArrayInput(['command' => $name] + $options), $output))->toBe(0)
            ->and($output->fetch())->toContain('cleanup')->not->toContain('secret');
    }
});

it('rejects invalid scheduler options before constructing services', function (string $action, array $options): void {
    $calls = 0;
    $tester = new CommandTester(new SchedulerCommand($action, function () use (&$calls): Scheduler {
        $calls++;
        throw new LogicException('Factory must not run.');
    }));
    expect(fn () => $tester->execute($options))->toThrow(InvalidArgumentException::class)
        ->and($calls)->toBe(0);
})->with([
    ['run', ['--from' => '2026-02-30T00:00:00Z']],
    ['run', ['--until' => '2026-01-01']],
    ['run', ['--from' => '2026-01-02T00:00:00Z', '--until' => '2026-01-01T00:00:00Z']],
    ['work', ['--max-seconds' => '0']],
    ['work', ['--poll-seconds' => '61']],
]);

it('creates a fresh scheduler on repeated command invocations', function (): void {
    $calls = 0;
    $command = new SchedulerCommand('list', function () use (&$calls): Scheduler {
        $calls++;
        return new Scheduler(config: ['enabled' => true, 'registry' => static fn (): Registry => new Registry()]);
    });
    $tester = new CommandTester($command);
    $command->handleSignal(15);
    $command->reset();
    expect($tester->execute([]))->toBe(0)->and($tester->execute([]))->toBe(0)->and($calls)->toBe(2);
});

it('validates the injected queue configuration before opening scheduler history', function (): void {
    $scheduler = new Scheduler(
        config: ['enabled' => true, 'driver' => 'mysql'],
        queueConfig: ['enabled' => true, 'driver' => 'sync'],
    );
    expect(fn () => $scheduler->run())->toThrow(LogicException::class, 'sync');
});
