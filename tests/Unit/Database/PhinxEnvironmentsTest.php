<?php

declare(strict_types=1);

use Mammu\Database\PhinxEnvironments;
use Mammu\Enum\DbDriver;

it('maps a sqlite config', function (): void {
    $envs = PhinxEnvironments::fromDbConfigs([
        'default' => ['driver' => DbDriver::SQLite, 'database' => ':memory:'],
    ]);

    expect($envs)->toBe([
        'default' => ['adapter' => 'sqlite', 'name' => ':memory:', 'suffix' => ''],
    ]);
});

it('maps a mysql config with a legacy numeric driver and aliases', function (): void {
    $envs = PhinxEnvironments::fromDbConfigs([
        'prd' => [
            'driver' => DbDriver::MySQL->value,
            'hostname' => 'db.local',
            'username' => 'root',
            'password' => 'secret',
            'database' => 'app',
        ],
    ]);

    expect($envs['prd'])->toBe([
        'adapter' => 'mysql',
        'host' => 'db.local',
        'name' => 'app',
        'user' => 'root',
        'pass' => 'secret',
        'port' => 3306,
        'charset' => 'utf8mb4',
        'collation' => 'utf8mb4_unicode_ci',
    ]);
});

it('applies postgresql defaults', function (): void {
    $envs = PhinxEnvironments::fromDbConfigs([
        'pg' => [
            'driver' => DbDriver::PostgreSQL,
            'host' => 'h',
            'user' => 'u',
            'pass' => 'p',
            'database' => 'd',
        ],
    ]);

    expect($envs['pg'])->toMatchArray([
        'adapter' => 'pgsql',
        'port' => 5432,
        'charset' => 'utf8',
    ])->and($envs['pg'])->not->toHaveKey('collation');
});

it('applies sql server defaults and respects explicit values', function (): void {
    $envs = PhinxEnvironments::fromDbConfigs([
        'sqlsrv' => [
            'driver' => DbDriver::SQLServer,
            'host' => 'h',
            'user' => 'u',
            'pass' => 'p',
            'database' => 'd',
            'port' => 1444,
            'charset' => 'UTF-8',
            'collation' => 'custom',
            'suffix' => 'suffix',
        ],
    ]);

    expect($envs['sqlsrv'])->toMatchArray([
        'adapter' => 'sqlsrv',
        'port' => 1444,
        'charset' => 'UTF-8',
        'collation' => 'custom',
    ]);
});

it('skips entries without a driver or database', function (): void {
    $envs = PhinxEnvironments::fromDbConfigs([
        'no_driver' => ['database' => 'x', 'host' => 'h', 'user' => 'u', 'pass' => 'p'],
        'no_database' => ['driver' => DbDriver::MySQL, 'host' => 'h', 'user' => 'u', 'pass' => 'p'],
        'not_an_array' => 'invalid',
    ]);

    expect($envs)->toBe([]);
});

it('skips server drivers missing host, user or pass', function (): void {
    $base = ['driver' => DbDriver::MySQL, 'database' => 'd', 'host' => 'h', 'user' => 'u', 'pass' => 'p'];

    $envs = PhinxEnvironments::fromDbConfigs([
        'no_host' => array_diff_key($base, ['host' => true]),
        'no_user' => array_diff_key($base, ['user' => true]),
        'no_pass' => array_diff_key($base, ['pass' => true]),
        'ok' => $base,
    ]);

    expect(array_keys($envs))->toBe(['ok']);
});

it('falls back to mysql for an unknown driver', function (): void {
    $envs = PhinxEnvironments::fromDbConfigs([
        'unknown' => [
            'driver' => 'not-a-driver',
            'host' => 'h',
            'user' => 'u',
            'pass' => 'p',
            'database' => 'd',
        ],
    ]);

    expect($envs['unknown']['adapter'])->toBe('mysql');
});
