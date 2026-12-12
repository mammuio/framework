<?php

declare(strict_types=1);

namespace Tests\Integration;

use Mammu\Enum\DbDriver;
use Mammu\Queue\Installer as QueueInstaller;
use Mammu\Scheduler\Installer as SchedulerInstaller;
use Mammu\Scheduler\Observer;
use PDO;

/**
 * Regression: the scheduler panel must cost what the window holds, not what the history holds. Needs a disposable
 * MySQL: MAMMU_TEST_MYSQL_PORT=33306 MAMMU_TEST_MYSQL_PASSWORD=... composer test
 */
it('reads the 24h window by index and still finds the last run of tasks that did not run in it', function (): void {
    $port = (int) getenv('MAMMU_TEST_MYSQL_PORT');
    $password = (string) (getenv('MAMMU_TEST_MYSQL_PASSWORD') ?: '');
    $admin = new PDO("mysql:host=127.0.0.1;port={$port}", 'root', $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $admin->exec('DROP DATABASE IF EXISTS mammu_observer_window_test');
    $admin->exec('CREATE DATABASE mammu_observer_window_test');
    $db = ['default' => [
        'driver' => DbDriver::MySQL, 'hostname' => '127.0.0.1', 'port' => $port, 'username' => 'root',
        'password' => $password, 'database' => 'mammu_observer_window_test', 'extras' => [],
    ]];

    try {
        (new QueueInstaller(['enabled' => true, 'driver' => 'mysql', 'database' => 'default'], $db))->install();
        (new SchedulerInstaller(['enabled' => true, 'scope' => 'test', 'database' => 'default'], $db))->install();
        $pdo = new PDO("mysql:host=127.0.0.1;port={$port};dbname=mammu_observer_window_test", 'root', $password, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        ]);
        $pdo->exec("SET time_zone = '+00:00'");

        $pdo->exec('SET SESSION cte_max_recursion_depth = 5000');
        // 3,000 old occurrences of a busy task plus one recent; a weekly task that last ran 3 days ago.
        $pdo->exec("INSERT INTO mammu_scheduler_occurrences (id,scope,task_id,task_version,scheduled_at,category,priority,
            definition,trigger_kind,instance_id,state,correlation_id,created_at,updated_at)
            WITH RECURSIVE n(i) AS (SELECT 1 UNION ALL SELECT i + 1 FROM n WHERE i < 3000)
            SELECT CONCAT('busy-', i),'test','busy',1,UTC_TIMESTAMP() - INTERVAL (i + 2000) MINUTE,'c',0,'{}','cron','i',
                'completed','c',UTC_TIMESTAMP(6),UTC_TIMESTAMP(6) FROM n");
        $pdo->exec("INSERT INTO mammu_scheduler_occurrences (id,scope,task_id,task_version,scheduled_at,category,priority,
            definition,trigger_kind,instance_id,state,correlation_id,created_at,updated_at) VALUES
            ('busy-now','test','busy',1,UTC_TIMESTAMP() - INTERVAL 1 MINUTE,'c',0,'{}','cron','i','completed','c',
                UTC_TIMESTAMP(6),UTC_TIMESTAMP(6)),
            ('weekly-old','test','weekly',1,UTC_TIMESTAMP() - INTERVAL 3 DAY,'c',0,'{}','cron','i','completed','c',
                UTC_TIMESTAMP(6),UTC_TIMESTAMP(6))");

        $described = array_map(static fn (string $id): array => [
            'id' => $id, 'job' => 'j', 'category' => 'c', 'active' => true, 'missed' => 'skip',
            'calendar' => ['kind' => 'every', 'seconds' => 86400 * 30], 'nextAt' => null,
        ], ['busy', 'weekly', 'never']);
        $tasks = array_column((new Observer($pdo, 'test'))->tasks($described), null, 'id');

        expect($tasks['busy']['last24h']['runs'])->toBe(1)
            ->and($tasks['weekly']['lastScheduledAt'])->not->toBeNull()
            ->and($tasks['weekly']['lastState'])->toBe('completed')
            ->and($tasks['never']['lastScheduledAt'])->toBeNull();

        $plan = $pdo->query("EXPLAIN SELECT task_id FROM mammu_scheduler_occurrences
            WHERE scope = 'test' AND scheduled_at >= UTC_TIMESTAMP() - INTERVAL 24 HOUR")->fetch(PDO::FETCH_ASSOC);
        expect($plan['key'])->toBe('idx_scheduler_window');
    } finally {
        $admin->exec('DROP DATABASE IF EXISTS mammu_observer_window_test');
    }
})->skip(fn (): bool => getenv('MAMMU_TEST_MYSQL_PORT') === false, 'Set MAMMU_TEST_MYSQL_PORT to a disposable MySQL.');
