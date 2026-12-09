<?php

declare(strict_types=1);

use Mammu\Database\Dialect\SqliteDialect;
use Mammu\Monitor\Api\MonitorApi;
use Mammu\Monitor\Config;
use Mammu\Monitor\Reader;
use Tests\Fixtures\Monitor\SqliteSchema;

it('disables the API before opening a database connection', function (): void {
    $api = new MonitorApi(Config::fromArray([]));

    expect($api->handle('routes', []))->toBe(['Monitor API disabled', [], 404]);
});

it('validates endpoint parameters before database access', function (): void {
    $api = new MonitorApi(Config::fromArray(['api' => ['enabled' => true]]));

    foreach ([
        ['unknown', [], 404],
        ['request', ['id' => "invalid\n"], 422],
        ['execution', ['id' => 'invalid'], 422],
        ['routes', ['from' => '2026-02-30 00:00:00'], 422],
        ['routes', ['limit' => 1001], 422],
        ['routes', ['orderBy' => 'invalid'], 422],
        ['routes', ['from' => '2026-12-07 00:00:00', 'to' => '2026-12-06 00:00:00'], 422],
    ] as [$endpoint, $params, $status]) {
        expect($api->handle($endpoint, $params)[2])->toBe($status);
    }
});

it('queries an injected reader and reports missing request details', function (): void {
    $pdo = new PDO('sqlite::memory:');
    SqliteSchema::create($pdo);
    $config = Config::fromArray(['api' => ['enabled' => true]]);
    $api = new MonitorApi($config, new Reader($config, pdo: $pdo, dialect: new SqliteDialect()));

    expect($api->handle('routes', [
        'from' => '2026-12-06 00:00:00', 'to' => '2026-12-07 00:00:00',
    ]))->toBe(['', [], 200])
        ->and($api->handle('request', ['id' => 'abcdefgh1234']))
        ->toBe(['Request not found', [], 404]);
});
