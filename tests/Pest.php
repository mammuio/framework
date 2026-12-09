<?php

declare(strict_types=1);

use Mammu\Database\ConnectionManager;
use Mammu\Database\Create;
use Mammu\Database\Delete;
use Mammu\Database\Read;
use Mammu\Database\Update;
use Mammu\Enum\DbDriver;
use Mammu\Foundation\ConfigRepository;
use Mammu\Model\ModelContext;

/**
 * @param list<string> $statements
 */
function createTestConnections(array $statements = []): ConnectionManager {
    $config = ConfigRepository::fromArray([
        'db' => [
            'default' => [
                'driver' => DbDriver::SQLite,
                'database' => ':memory:',
            ],
        ],
        'settings' => ['strictQueries' => false],
    ]);

    $connections = new ConnectionManager($config);
    $pdo = $connections->getConnection();

    foreach ($statements as $statement) {
        $pdo->exec($statement);
    }

    return $connections;
}

/**
 * Boots an in-memory SQLite ModelContext with the users/products/notes fixture tables.
 */
function createModelTestContext(): ModelContext {
    $config = ConfigRepository::fromArray([
        'db' => [
            'default' => [
                'driver' => DbDriver::SQLite,
                'database' => ':memory:',
            ],
        ],
        'settings' => ['strictQueries' => false],
    ]);

    $connections = new ConnectionManager($config);
    $pdo = $connections->getConnection();
    $pdo->exec('CREATE TABLE users (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL, email TEXT NOT NULL, role TEXT NULL, token TEXT NULL, created_at TEXT NULL, updated_at TEXT NULL)');
    $pdo->exec('CREATE TABLE products (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER NOT NULL, title TEXT NOT NULL, price NUMERIC NULL)');
    $pdo->exec('CREATE TABLE notes (id INTEGER PRIMARY KEY AUTOINCREMENT, title TEXT NOT NULL, deleted_at TEXT NULL)');

    $context = new ModelContext(
        config: $config,
        connections: $connections,
        read: new Read($connections),
        create: new Create($connections),
        update: new Update($connections),
        delete: new Delete($connections),
    );

    ModelContext::setCurrent($context);

    return $context;
}

function shutdownModelTestContext(ModelContext $context): void {
    $context->reset();
    ModelContext::setCurrent(null);
}

pest()->in('Unit');
