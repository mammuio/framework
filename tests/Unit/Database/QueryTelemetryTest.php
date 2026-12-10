<?php

declare(strict_types=1);

use Mammu\Database\ConnectionManager;
use Mammu\Database\Create;
use Mammu\Database\Delete;
use Mammu\Database\Read;
use Mammu\Database\Update;
use Mammu\Enum\DbDriver;
use Mammu\Foundation\ConfigRepository;
use Mammu\Foundation\Container;
use Mammu\Monitor\Config as MonitorConfig;
use Mammu\Monitor\Monitor;
use Mammu\Runtime\Application;
use Tests\Fixtures\Monitor\SpySink;

it('records every Create, Read, Update and Delete statement as a monitored query', function (): void {
    $connections = new ConnectionManager(ConfigRepository::fromArray([
        'db' => ['default' => ['driver' => DbDriver::SQLite, 'database' => ':memory:']],
    ]));
    $connections->getConnection()->exec('CREATE TABLE users (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL)');

    $sink = new SpySink();
    $monitor = new Monitor(
        MonitorConfig::fromArray(['enabled' => true, 'sample' => ['normal' => 1]]),
        [],
        $sink,
        null,
        null,
        null,
        null,
        static function (): void {},
        'testing',
    );
    $connections->setMonitor($monitor);

    $app = new Application(new ConfigRepository(), new Container(), null, $monitor);
    $app->run(static function () use ($connections): array {
        (new Create($connections))->insert('users', ['name' => 'Alice']);
        (new Create($connections))->batch('users', [['name' => 'Bob']]);
        (new Read($connections))->select('users');
        (new Update($connections))->update('users', ['name' => 'Ann'], 'WHERE id = :id', ['id' => 1]);
        (new Delete($connections))->delete('users', 'WHERE id = :id', ['id' => 1]);

        return ['body' => 'ok', 'status' => 200, 'headers' => []];
    }, static function (): void {});

    $request = $sink->batches[0]['requests'][0] ?? [];
    $queries = $sink->batches[0]['queries'] ?? [];

    expect($request['query_count'] ?? count($queries))->toBe(5)
        ->and($queries)->toHaveCount(5);
});

it('measures nothing and keeps working when no monitor is attached', function (): void {
    $connections = new ConnectionManager(ConfigRepository::fromArray([
        'db' => ['default' => ['driver' => DbDriver::SQLite, 'database' => ':memory:']],
    ]));
    $connections->getConnection()->exec('CREATE TABLE t (id INTEGER)');

    expect((new Read($connections))->select('t'))->toBe([]);
});
