<?php

declare(strict_types=1);

namespace Tests\Unit\Console;

use InvalidArgumentException;
use LogicException;
use Mammu\Console\Runner;
use Mammu\Foundation\ConfigRepository;
use Mammu\Queue\Command\CommandContext;
use Mammu\Queue\Command\Manifest;
use Mammu\Queue\Command\OutboxControlCommand;
use Mammu\Queue\Command\Relay;
use Mammu\Queue\Command\Status;
use Mammu\Queue\Command\Work;
use Mammu\Queue\Installer;
use Mammu\Queue\MySQLStore;
use Mammu\Queue\Store;
use PDO;
use PDOStatement;
use RuntimeException;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Tester\CommandTester;

it('registers all queue command help without opening services', function (): void {
    $runner = Runner::fromConfig(new ConfigRepository(['settings' => ['queue' => 'invalid']]));
    foreach (['queue:status', 'queue:work', 'queue:outbox:install', 'queue:outbox:relay',
        'queue:outbox:manifest', 'queue:outbox:control'] as $name) {
        $output = new BufferedOutput();
        expect($runner->run(new ArrayInput(['command' => $name, '--help' => true]), $output))->toBe(0)
            ->and($output->fetch())->toContain($name);
    }
});

it('reports the selected queue with injected configuration and a fresh store per run', function (): void {
    $store = $this->createMock(Store::class);
    $store->expects($this->exactly(2))->method('status')->with('emails')->willReturn(['pending' => 3]);
    $calls = 0;
    $context = new CommandContext(new ConfigRepository([
        'settings' => ['queue' => ['enabled' => true, 'driver' => 'mysql', 'leaseSeconds' => 17]],
        'db' => ['operations' => ['password' => 'secret']],
    ]), function (array $config, array $databases) use ($store, &$calls): Store {
        $calls++;
        expect($config['leaseSeconds'])->toBe(17)->and($databases['operations']['password'])->toBe('secret');
        return $store;
    });
    $tester = new CommandTester(new Status($context));
    for ($i = 0; $i < 2; $i++) {
        expect($tester->execute(['--queue' => 'emails']))->toBe(0)
            ->and(json_decode($tester->getDisplay(), true))->toBe(['pending' => 3]);
    }
    expect($calls)->toBe(2);
});

it('rejects disabled and sync queue operations before opening a store', function (array $config): void {
    $context = new CommandContext(
        new ConfigRepository(['settings' => ['queue' => $config]]),
        function (): Store { throw new RuntimeException('Store must not open.'); },
    );
    expect(fn () => (new CommandTester(new Status($context)))->execute([]))->toThrow(LogicException::class);
})->with([[['enabled' => false]], [['enabled' => true, 'driver' => 'sync']]]);

it('validates queue options before opening infrastructure', function (string $class, array $options, string $message): void {
    $context = new CommandContext(new ConfigRepository());
    expect(fn () => (new CommandTester(new $class($context)))->execute($options))
        ->toThrow(InvalidArgumentException::class, $message);
})->with([
    [Status::class, ['--queue' => '../invalid'], 'Invalid queue name'],
    [Work::class, ['--max-jobs' => '0'], '--max-jobs'],
    [Work::class, ['--max-seconds' => '86401'], '--max-seconds'],
    [Work::class, ['--memory' => '15'], '--memory'],
    [Work::class, ['--max-jobs' => '1e3'], '--max-jobs'],
    [Relay::class, ['--limit' => '10001'], '--limit'],
    [Manifest::class, [], '--source-id'],
    [Manifest::class, ['--source-id' => '../invalid', '--generation' => 'g1', '--destination-id' => 'queue'], 'Invalid control identity'],
    [OutboxControlCommand::class, ['action' => 'unknown'], 'Unknown control action'],
    [OutboxControlCommand::class, ['action' => 'install'], '--database'],
    [OutboxControlCommand::class, ['action' => 'freeze'], '--actor'],
    [OutboxControlCommand::class, ['action' => 'compact', '--actor' => 'operator', '--reason' => 'maintenance', '--limit' => '1001'], '--limit'],
    [OutboxControlCommand::class, ['action' => 'certify', '--actor' => 'operator', '--reason' => 'maintenance', '--operation' => 'invalid'], '32 hexadecimal'],
    [OutboxControlCommand::class, ['action' => 'destination', '--actor' => 'operator', '--reason' => 'maintenance'], '--destination'],
]);

it('validates the worker bootstrap before opening the store', function (): void {
    $context = new CommandContext(new ConfigRepository(['settings' => ['queue' => [
        'enabled' => true, 'driver' => 'mysql', 'workerBootstrap' => 'relative.php',
    ]]]), function (): Store { throw new RuntimeException('Store must not open.'); });
    expect(fn () => (new CommandTester(new Work($context)))->execute([]))
        ->toThrow(InvalidArgumentException::class, 'workerBootstrap');
});

it('resets worker signal state and uses the injected lease policy on subsequent runs', function (): void {
    $store = $this->createMock(Store::class);
    $store->expects($this->exactly(2))->method('startWorker')->with('emails')->willReturn('worker');
    $store->expects($this->exactly(2))->method('stopWorker')->with('worker');
    $store->expects($this->once())->method('reserve')->with('emails', 'worker', 17)->willReturn(null);
    $calls = 0;
    $command = null;
    $context = new CommandContext(new ConfigRepository(['settings' => ['queue' => [
        'enabled' => true, 'driver' => 'mysql', 'workerBootstrap' => __FILE__, 'leaseSeconds' => 17,
    ]]]), function () use ($store, &$calls, &$command): Store {
        if ($calls++ === 0) {
            $command->handleSignal(15);
        }
        return $store;
    });
    $command = new Work($context);
    $runner = new Runner(new Application());
    $runner->register($command);
    for ($i = 0; $i < 2; $i++) {
        $output = new BufferedOutput();
        expect($runner->run(new ArrayInput(['command' => 'queue:work', '--queue' => 'emails',
            '--stop-when-empty' => true]), $output))->toBe(0)
            ->and($output->fetch())->toContain('Attempts processed: 0');
    }
});

it('cleans up a failed worker and sanitizes errors while allowing a later execution', function (): void {
    $store = $this->createMock(Store::class);
    $store->method('startWorker')->willReturn('worker');
    $store->expects($this->exactly(2))->method('stopWorker')->with('worker');
    $calls = 0;
    $store->method('reserve')->willReturnCallback(function () use (&$calls): ?array {
        if ($calls++ === 0) {
            throw new RuntimeException('secret-password');
        }
        return null;
    });
    $runner = new Runner(new Application());
    $runner->register(new Work(new CommandContext(new ConfigRepository(['settings' => ['queue' => [
        'enabled' => true, 'driver' => 'mysql', 'workerBootstrap' => __FILE__,
    ]]]), static fn (): Store => $store)));
    $output = new BufferedOutput();
    $input = ['command' => 'queue:work', '--stop-when-empty' => true];
    expect($runner->run(new ArrayInput($input), $output))->toBe(1)
        ->and($output->fetch())->not->toContain('secret-password')
        ->and($runner->run(new ArrayInput($input), new BufferedOutput()))->toBe(0);
});

it('rejects non-object evidence and existing output before accessing the authority', function (): void {
    $path = tempnam(sys_get_temp_dir(), 'mammu-cli-');
    file_put_contents($path, '[]');
    try {
        $tester = new CommandTester(new OutboxControlCommand(new CommandContext(new ConfigRepository())));
        expect(fn () => $tester->execute(['action' => 'quarantine', '--actor' => 'operator',
            '--reason' => 'maintenance', '--identity' => $path]))
            ->toThrow(InvalidArgumentException::class, 'JSON object');
        expect(fn () => $tester->execute(['action' => 'freeze', '--output' => $path]))
            ->toThrow(InvalidArgumentException::class, 'new file');
        expect(file_get_contents($path))->toBe('[]');
    } finally {
        unlink($path);
    }
});

it('refuses stream wrappers in evidence paths before reading', function (): void {
    $tester = new CommandTester(new OutboxControlCommand(new CommandContext(new ConfigRepository())));
    expect(fn () => $tester->execute(['action' => 'quarantine', '--actor' => 'operator',
        '--reason' => 'maintenance', '--identity' => 'https://example.com/evidence']))
        ->toThrow(InvalidArgumentException::class, 'local file');
});

it('refuses unbound controlled MySQL publication before any writes', function (): void {
    $pdo = $this->createMock(PDO::class);
    $pdo->method('getAttribute')->with(PDO::ATTR_DRIVER_NAME)->willReturn('mysql');
    $pdo->method('inTransaction')->willReturn(false);
    $binding = $this->createMock(PDOStatement::class);
    $binding->method('fetchColumn')->willReturn(null);
    $pdo->expects($this->once())->method('prepare')
        ->with('SELECT binding FROM mammu_queue_outbox_binding WHERE singleton=1')->willReturn($binding);
    $pdo->expects($this->never())->method('beginTransaction');
    $pdo->method('query')->willReturnCallback(function (string $sql): PDOStatement {
        $statement = $this->createMock(PDOStatement::class);
        if ($sql === 'SHOW TABLES') {
            $statement->method('fetchAll')->willReturn(Installer::TABLES);
        } else {
            $statement->method('fetchColumn')->willReturn(match ($sql) {
                'SELECT VERSION()' => '8.4.0',
                'SELECT @@global.binlog_format' => 'ROW',
                default => null,
            });
        }
        return $statement;
    });
    $store = new MySQLStore($pdo, ['outboxControlDatabase' => 'authority']);
    expect(fn () => $store->publishOutbox([
        'name' => 'email.send', 'version' => 1, 'queue' => 'default', 'priority' => 0,
        'correlationId' => str_repeat('a', 32), 'parentExecutionId' => null, 'originRequestId' => null,
        'id' => str_repeat('b', 32),
    ]))->toThrow(LogicException::class, 'without binding');
});
