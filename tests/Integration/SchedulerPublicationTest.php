<?php

declare(strict_types=1);

namespace Tests\Integration;

use DateTimeImmutable;
use DateTimeZone;
use Mammu\Enum\DbDriver;
use Mammu\Queue\Installer as QueueInstaller;
use Mammu\Queue\Job;
use Mammu\Queue\Registry as JobRegistry;
use Mammu\Scheduler\Installer as SchedulerInstaller;
use Mammu\Scheduler\Registry as TaskRegistry;
use Mammu\Scheduler\Schedule;
use Mammu\Scheduler\Scheduler;
use Mammu\Scheduler\Task;
use PDO;

/**
 * Needs a disposable MySQL (the Outbox and the queue store are MySQL-only):
 * MAMMU_TEST_MYSQL_PORT=33306 MAMMU_TEST_MYSQL_PASSWORD=... composer test
 * It creates and drops its own database, `mammu_scheduler_test`.
 */
it('publishes a due task through the outbox using the consumer job registry', function (): void {
    $port = (int) getenv('MAMMU_TEST_MYSQL_PORT');
    $password = (string) (getenv('MAMMU_TEST_MYSQL_PASSWORD') ?: '');
    $admin = new PDO("mysql:host=127.0.0.1;port={$port}", 'root', $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $admin->exec('DROP DATABASE IF EXISTS mammu_scheduler_test');
    $admin->exec('CREATE DATABASE mammu_scheduler_test');

    $db = ['default' => [
        'driver' => DbDriver::MySQL,
        'hostname' => '127.0.0.1',
        'port' => $port,
        'username' => 'root',
        'password' => $password,
        'database' => 'mammu_scheduler_test',
        'extras' => [],
    ]];
    $queue = ['enabled' => true, 'driver' => 'mysql', 'database' => 'default'];
    $scheduler = ['enabled' => true, 'scope' => 'test', 'database' => 'default', 'lookbackSeconds' => 120];

    try {
        (new QueueInstaller($queue, $db))->install();
        (new SchedulerInstaller($scheduler, $db))->install();

        $anchor = new DateTimeImmutable('2026-12-07T00:00:00Z', new DateTimeZone('UTC'));
        $tasks = new TaskRegistry();
        $tasks->register(new Task('cleanup', 1, Schedule::every(60, $anchor), 'cleanup.run', [], queue: 'maintenance', priority: 7));
        $jobs = new JobRegistry();
        $jobs->register(new Job('cleanup.run', 1, static fn (array $payload): bool => $payload === [], static fn (): null => null));

        $now = new DateTimeImmutable('2026-12-07T00:02:00Z', new DateTimeZone('UTC'));
        $published = (new Scheduler(
            static fn (): DateTimeImmutable => $now,
            $scheduler + ['registry' => static fn (): TaskRegistry => $tasks],
            $queue,
            $jobs,
            $db,
        ))->run();

        expect($published)->not->toBeEmpty();

        $pdo = new PDO("mysql:host=127.0.0.1;port={$port};dbname=mammu_scheduler_test", 'root', $password);
        $row = $pdo->query('SELECT name, queue, priority FROM mammu_queue_jobs LIMIT 1')->fetch(PDO::FETCH_ASSOC);

        // Before the fix the publication threw "Job name/version not registered" for every task.
        expect($row)->toBe(['name' => 'cleanup.run', 'queue' => 'maintenance', 'priority' => 7]);
    } finally {
        $admin->exec('DROP DATABASE IF EXISTS mammu_scheduler_test');
    }
})->skip(fn (): bool => getenv('MAMMU_TEST_MYSQL_PORT') === false, 'Set MAMMU_TEST_MYSQL_PORT to a disposable MySQL.');
