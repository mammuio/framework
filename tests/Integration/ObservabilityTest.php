<?php

declare(strict_types=1);

namespace Tests\Integration;

use DateTimeImmutable;
use Mammu\Enum\DbDriver;
use Mammu\Events\Definition;
use Mammu\Events\Listener;
use Mammu\Events\Registry as EventRegistry;
use Mammu\Operations\ObservabilityApi;
use Mammu\Queue\Installer as QueueInstaller;
use Mammu\Queue\Observer as QueueObserver;
use Mammu\Scheduler\Installer as SchedulerInstaller;
use PDO;
use stdClass;

/**
 * Needs a disposable MySQL: MAMMU_TEST_MYSQL_PORT=33306 MAMMU_TEST_MYSQL_PASSWORD=... composer test
 * It creates and drops its own database, `mammu_observability_test`. The observers are read-only, so the fixtures
 * are rows exactly as the queue and the scheduler write them.
 */
it('reports stalled queues, exact job stats, event delivery and scheduler liveness', function (): void {
    $port = (int) getenv('MAMMU_TEST_MYSQL_PORT');
    $password = (string) (getenv('MAMMU_TEST_MYSQL_PASSWORD') ?: '');
    $admin = new PDO("mysql:host=127.0.0.1;port={$port}", 'root', $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $admin->exec('DROP DATABASE IF EXISTS mammu_observability_test');
    $admin->exec('CREATE DATABASE mammu_observability_test');

    $db = ['default' => [
        'driver' => DbDriver::MySQL,
        'hostname' => '127.0.0.1',
        'port' => $port,
        'username' => 'root',
        'password' => $password,
        'database' => 'mammu_observability_test',
        'extras' => [],
    ]];
    $queue = ['enabled' => true, 'driver' => 'mysql', 'database' => 'default'];
    $scheduler = ['enabled' => true, 'scope' => 'test', 'database' => 'default'];

    try {
        (new QueueInstaller($queue, $db))->install();
        (new SchedulerInstaller($scheduler, $db))->install();

        $pdo = new PDO("mysql:host=127.0.0.1;port={$port};dbname=mammu_observability_test", 'root', $password, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        ]);
        $pdo->exec("SET time_zone = '+00:00'");

        $job = static function (string $id, string $name, string $queueName, string $state, string $correlation) use ($pdo): void {
            $pdo->prepare(
                "INSERT INTO mammu_queue_jobs (id,name,version,queue,priority,payload,correlation_id,state,available_at,
                attempt,max_attempts,timeout_seconds,created_at,finished_at)
                VALUES (?,?,1,?,0,'{}',?,?,UTC_TIMESTAMP(6) - INTERVAL 10 MINUTE,1,3,60,
                UTC_TIMESTAMP(6) - INTERVAL 10 MINUTE, IF(? IN ('completed','failed'), UTC_TIMESTAMP(6), NULL))",
            )->execute([$id, $name, $queueName, $correlation, $state, $state]);
        };
        $attempt = static function (string $execution, string $jobId, string $outcome, int $durationMs) use ($pdo): void {
            $pdo->prepare(
                "INSERT INTO mammu_queue_attempts (execution_id,job_id,attempt,worker_id,token,started_at,finished_at,
                wait_ms,duration_ms,outcome,reason)
                VALUES (?,?,1,'w','t',UTC_TIMESTAMP(6) - INTERVAL 5 MINUTE,UTC_TIMESTAMP(6) - INTERVAL 4 MINUTE,200,?,?,'x')",
            )->execute([$execution, $jobId, $durationMs, $outcome]);
        };

        // Nothing is running this queue: a due job and no live worker.
        $job(str_repeat('a', 32), 'mail.send', 'mail', 'pending', 'corr-1');
        foreach ([100, 200, 300, 400] as $index => $ms) {
            $id = str_repeat((string) $index, 32);
            $job($id, 'report.build', 'reports', 'completed', 'corr-2');
            $attempt(str_repeat('b', 31) . $index, $id, 'success', $ms);
        }
        $job(str_repeat('f', 32), 'report.build', 'reports', 'failed', 'corr-2');
        $attempt(str_repeat('e', 32), str_repeat('f', 32), 'failure', 50);
        $job(str_repeat('9', 32), 'events.audit', 'events', 'completed', 'corr-3');
        $attempt(str_repeat('d', 32), str_repeat('9', 32), 'success', 20);

        $observer = new QueueObserver($pdo);
        $queues = array_column($observer->queues(), null, 'queue');

        expect($queues['mail']['health'])->toBe('stalled')
            ->and($queues['mail']['readyBacklog'])->toBe(1)
            ->and($queues['mail']['activeWorkers'])->toBe(0)
            ->and($queues['reports']['lastHour']['failed'])->toBe(1);

        $stats = array_column($observer->stats(new DateTimeImmutable('-1 day'), new DateTimeImmutable('+1 hour')), null, 'name');
        // Four successes (100..400 ms) and one 50 ms failure: exact percentiles over the five attempts.
        expect($stats['report.build']['runs'])->toBe(5)
            ->and($stats['report.build']['failed'])->toBe(1)
            ->and($stats['report.build']['maxDurationMs'])->toBe(400)
            ->and($stats['report.build']['p50Ms'])->toBe(200)
            ->and($stats['report.build']['p95Ms'])->toBe(400);

        expect($observer->jobs(correlationId: 'corr-2'))->toHaveCount(5)
            ->and($observer->jobs(names: []))->toBe([]);

        // Events: an async listener is a queue job named events.<listener>.
        $events = new EventRegistry();
        $events->register(new Definition('user.created', 1, stdClass::class, static fn (): array => [], static fn (): object => new stdClass(), static fn (): bool => true));
        $events->listen(new Listener('audit', 'user.created', 1, static function (): void {
        }, async: true, queue: 'events'));
        $events->listen(new Listener('inline', 'user.created', 1, static function (): void {
        }));

        $api = new ObservabilityApi(static fn (): PDO => $pdo, $scheduler, $events);
        [, $catalog] = $api->handle('events');
        $listeners = array_column($catalog['events'][0]['listeners'], null, 'name');

        expect($listeners['audit']['delivery']['runs'])->toBe(1)
            ->and($listeners['inline']['delivery'])->toBeNull();
        expect($api->handle('eventTrace', ['id' => 'corr-3'])[1]['items'])->toHaveCount(1)
            ->and($api->handle('outbox')[1]['installed'])->toBeTrue()
            ->and($api->handle('outbox')[1]['pending'])->toBe(0);

        // Scheduler liveness: a scope without a heartbeat means scheduler:work is not running.
        $pdo->exec("INSERT INTO mammu_scheduler_scopes (scope, heartbeat_at) VALUES ('test', UTC_TIMESTAMP(6) - INTERVAL 5 MINUTE)");
        [, $health] = $api->handle('health');
        $codes = array_column($health['alerts'], 'code');

        expect($health['status'])->toBe('critical')
            ->and($codes)->toContain('queue.stalled', 'scheduler.down', 'queue.failures');

        $api->addCheck(static fn (): array => [ObservabilityApi::alert('warning', 'app.custom', 'custom')]);
        expect(array_column($api->handle('health')[1]['alerts'], 'code'))->toContain('app.custom')
            ->and($api->handle('bogus')[2])->toBe(404)
            ->and($api->handle('job', ['id' => str_repeat('c', 32)])[2])->toBe(404)
            ->and($api->handle('stats', ['from' => 'x'])[2])->toBe(422);
    } finally {
        $admin->exec('DROP DATABASE IF EXISTS mammu_observability_test');
    }
})->skip(fn (): bool => getenv('MAMMU_TEST_MYSQL_PORT') === false, 'Set MAMMU_TEST_MYSQL_PORT to a disposable MySQL.');
