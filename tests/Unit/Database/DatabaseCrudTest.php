<?php

declare(strict_types=1);

use Mammu\Database\ConnectionManager;
use Mammu\Database\Create;
use Mammu\Database\Delete;
use Mammu\Database\PhinxEnvironments;
use Mammu\Database\Read;
use Mammu\Database\Update;
use Mammu\Enum\DbDriver;
use Mammu\Foundation\ConfigRepository;

function createSqliteConnections(): ConnectionManager {
    $config = ConfigRepository::fromArray([
        'db' => [
            'default' => [
                'driver' => DbDriver::SQLite,
                'database' => ':memory:',
            ],
        ],
    ]);

    $connections = new ConnectionManager($config);
    $pdo = $connections->getConnection();
    $pdo->exec('CREATE TABLE users (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL, role TEXT NOT NULL)');

    return $connections;
}

it('executes Create, Read, Update, and Delete operations against SQLite', function (): void {
    $connections = createSqliteConnections();
    $create = new Create($connections);
    $read = new Read($connections);
    $update = new Update($connections);
    $delete = new Delete($connections);

    $id = $create->insert('users', ['name' => 'Alice', 'role' => 'admin']);
    $batchCount = $create->batch('users', [
        ['name' => 'Bob', 'role' => 'member'],
        ['name' => 'Carol', 'role' => 'member'],
    ]);

    expect($id)->toBe('1')
        ->and($batchCount)->toBe(2);

    $members = $read->select('users', 'WHERE role = :role ORDER BY id ASC', ['role' => 'member']);
    expect($members)->toHaveCount(2)
        ->and($members[0]['name'])->toBe('Bob');

    $updated = $update->update('users', ['role' => 'editor'], 'WHERE name = :name', ['name' => 'Bob']);
    expect($updated)->toBe(1);

    $deleted = $delete->delete('users', 'WHERE name = :name', ['name' => 'Carol']);
    expect($deleted)->toBe(1);

    $all = $read->select('users', 'ORDER BY id ASC');
    expect($all)->toHaveCount(2);
});

it('rolls back open transactions on reset and translates Phinx environments', function (): void {
    $connections = createSqliteConnections();
    $create = new Create($connections);
    $read = new Read($connections);

    $connections->beginTransaction();
    $create->insert('users', ['name' => 'Temp', 'role' => 'guest']);
    expect($connections->inTransaction())->toBeTrue();

    $connections->reset();
    expect($connections->inTransaction())->toBeFalse()
        ->and($read->select('users'))->toHaveCount(0);

    expect($connections->verifyTableExist('users'))->toBeTrue()
        ->and($connections->getColumnsForTable('users'))->toHaveCount(3);

    $phinxEnvs = PhinxEnvironments::fromDbConfigs([
        'default' => ['driver' => DbDriver::MySQL, 'host' => '127.0.0.1', 'database' => 'app', 'user' => 'root', 'pass' => 'secret'],
        'local' => ['driver' => DbDriver::SQLite->value, 'database' => ':memory:'],
    ]);

    expect($phinxEnvs['default']['adapter'])->toBe('mysql')
        ->and($phinxEnvs['local']['adapter'])->toBe('sqlite');
});
