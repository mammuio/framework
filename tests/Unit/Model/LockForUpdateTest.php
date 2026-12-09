<?php

declare(strict_types=1);

use Mammu\Database\ConnectionManager;
use Mammu\Database\Create;
use Mammu\Database\Delete;
use Mammu\Database\Dialect\MySqlDialect;
use Mammu\Database\Dialect\PostgreSqlDialect;
use Mammu\Database\Dialect\SqliteDialect;
use Mammu\Database\Dialect\SqlServerDialect;
use Mammu\Database\Read;
use Mammu\Database\Update;
use Mammu\Enum\DbDriver;
use Mammu\Foundation\ConfigRepository;
use Mammu\Model\MetadataCache;
use Mammu\Model\{ModelContext};
use Mammu\Model\QueryBuilder;
use Tests\Fixtures\Models\LockTestFixture;

beforeEach(function (): void {
    MetadataCache::clear();
});

// ── Dialect-level lock clause tests ──────────────────────────────────────────

it('mysql dialect returns FOR UPDATE lock clause', function (): void {
    $dialect = new MySqlDialect();
    expect($dialect->lockClause())->toBe(' FOR UPDATE');
});

it('postgresql dialect returns FOR UPDATE lock clause', function (): void {
    $dialect = new PostgreSqlDialect();
    expect($dialect->lockClause())->toBe(' FOR UPDATE');
});

it('sqlite dialect throws LogicException for lock clause', function (): void {
    $dialect = new SqliteDialect();
    expect(fn () => $dialect->lockClause())
        ->toThrow(LogicException::class, 'SQLite does not support SELECT FOR UPDATE locking.');
});

it('sqlserver dialect throws LogicException for lock clause', function (): void {
    $dialect = new SqlServerDialect();
    expect(fn () => $dialect->lockClause())
        ->toThrow(LogicException::class, 'SQL Server does not support SELECT FOR UPDATE; use UPDLOCK table hint instead.');
});

// ── QueryBuilder SQL generation tests ────────────────────────────────────────

it('QueryBuilder with MySQL config appends FOR UPDATE when lockForUpdate is set', function (): void {
    $configDb = [
        'driver' => DbDriver::MySQL,
        'hostname' => '127.0.0.1',
        'database' => 'test',
        'port' => 3306,
    ];

    $qb = new QueryBuilder(LockTestFixture::class, null, $configDb, false);
    $qb->lockForUpdate();

    $sql = $qb->writeQuery();
    expect($sql)->toMatch('/FOR UPDATE$/i');
});

it('QueryBuilder with PostgreSQL config appends FOR UPDATE when lockForUpdate is set', function (): void {
    $configDb = [
        'driver' => DbDriver::PostgreSQL,
        'hostname' => '127.0.0.1',
        'database' => 'test',
        'port' => 5432,
    ];

    $qb = new QueryBuilder(LockTestFixture::class, null, $configDb, false);
    $qb->lockForUpdate();

    $sql = $qb->writeQuery();
    expect($sql)->toMatch('/FOR UPDATE$/i');
});

it('QueryBuilder without lockForUpdate does not append FOR UPDATE', function (): void {
    $configDb = [
        'driver' => DbDriver::MySQL,
        'hostname' => '127.0.0.1',
        'database' => 'test',
        'port' => 3306,
    ];

    $qb = new QueryBuilder(LockTestFixture::class, null, $configDb, false);

    $sql = $qb->writeQuery();
    expect($sql)->not->toMatch('/FOR UPDATE/i');
});

it('QueryBuilder getLockMode returns null when not set', function (): void {
    $configDb = [
        'driver' => DbDriver::MySQL,
        'hostname' => '127.0.0.1',
        'database' => 'test',
        'port' => 3306,
    ];

    $qb = new QueryBuilder(LockTestFixture::class, null, $configDb, false);
    expect($qb->getLockMode())->toBeNull();
});

// ── ModelQuery integration tests (SQLite) ────────────────────────────────────

it('ModelQuery lockForUpdate appends FOR UPDATE to SQL on MySQL dialect', function (): void {
    $context = createModelTestContextWithDialect('mysql');

    try {
        $query = LockTestFixture::find()->lockForUpdate();
        $sql = $query->getRowQuery();
        expect($sql)->toMatch('/FOR UPDATE$/i');
    } finally {
        shutdownModelTestContext($context);
    }
});

it('ModelQuery lockForUpdate appends FOR UPDATE to SQL on PostgreSQL dialect', function (): void {
    $context = createModelTestContextWithDialect('postgresql');

    try {
        $query = LockTestFixture::find()->lockForUpdate();
        $sql = $query->getRowQuery();
        expect($sql)->toMatch('/FOR UPDATE$/i');
    } finally {
        shutdownModelTestContext($context);
    }
});

it('ModelQuery lockForUpdate throws when executing on SQLite', function (): void {
    $context = createModelTestContextWithDialect('sqlite');

    try {
        $query = LockTestFixture::find()->lockForUpdate();
        expect(fn () => $query->all())
            ->toThrow(LogicException::class, 'SQLite does not support SELECT FOR UPDATE locking.');
    } finally {
        shutdownModelTestContext($context);
    }
});

it('ModelQuery lockForUpdate throws when executing on SQL Server', function (): void {
    $context = createModelTestContextWithDialect('sqlserver');

    try {
        $query = LockTestFixture::find()->lockForUpdate();
        expect(fn () => $query->all())
            ->toThrow(LogicException::class, 'SQL Server does not support SELECT FOR UPDATE; use UPDLOCK table hint instead.');
    } finally {
        shutdownModelTestContext($context);
    }
});

// ── Clone isolation ──────────────────────────────────────────────────────────

it('ModelQuery clone does not share lock state', function (): void {
    $context = createModelTestContextWithDialect('mysql');

    try {
        $query = LockTestFixture::find()->lockForUpdate();
        $cloned = clone $query;

        $sqlWithLock = $query->getRowQuery();
        $sqlWithoutLock = $cloned->getRowQuery();

        expect($sqlWithLock)->toMatch('/FOR UPDATE$/i')
            ->and($sqlWithoutLock)->not->toMatch('/FOR UPDATE/i');
    } finally {
        shutdownModelTestContext($context);
    }
});

// ── Transaction and rollback ─────────────────────────────────────────────────

it('lockForUpdate works within an active transaction on MySQL dialect', function (): void {
    // Verify SQL generation with MySQL dialect (connection is SQLite for test reliability).
    $context = createModelTestContextWithDialect('mysql');

    try {
        $pdo = $context->connections->getConnection();
        $pdo->exec('CREATE TABLE lock_test (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL)');

        $pdo->beginTransaction();

        // Use MySQL dialect config but SQLite connection to verify SQL generation.
        $configDb = [
            'driver' => DbDriver::MySQL,
            'hostname' => '127.0.0.1',
            'database' => 'test',
            'port' => 3306,
        ];
        $qb = new QueryBuilder(LockTestFixture::class, null, $configDb, false);
        $qb->lockForUpdate();

        $sql = $qb->writeQuery();
        expect($sql)->toMatch('/FOR UPDATE$/i');

        $pdo->commit();
    } finally {
        shutdownModelTestContext($context);
    }
});

it('rollback after lock does not leak state', function (): void {
    // Use SQLite connection to test state isolation.
    $context = createModelTestContextWithDialect('mysql');

    try {
        $pdo = $context->connections->getConnection();
        $pdo->exec('CREATE TABLE lock_test (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL)');

        $pdo->beginTransaction();

        // Verify SQL has FOR UPDATE
        $query = LockTestFixture::find()->lockForUpdate();
        $sql = $query->getRowQuery();
        expect($sql)->toMatch('/FOR UPDATE$/i');

        $pdo->rollBack();

        // After rollback, query without lock should work
        $query2 = LockTestFixture::find();
        expect($query2->getRowQuery())->not->toMatch('/FOR UPDATE/i');
    } finally {
        shutdownModelTestContext($context);
    }
});

it('no cross-request state leakage after lockForUpdate', function (): void {
    $context = createModelTestContextWithDialect('mysql');

    try {
        $pdo = $context->connections->getConnection();
        $pdo->exec('CREATE TABLE lock_test (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL)');

        // First request with lock
        $query1 = LockTestFixture::find()->lockForUpdate();
        $sql1 = $query1->getRowQuery();
        expect($sql1)->toMatch('/FOR UPDATE$/i');

        // Simulate request reset
        $context->reset();

        // New request should not have lock
        $query2 = LockTestFixture::find();
        $sql2 = $query2->getRowQuery();
        expect($sql2)->not->toMatch('/FOR UPDATE/i');
    } finally {
        shutdownModelTestContext($context);
    }
});

// ── Helper ───────────────────────────────────────────────────────────────────

/**
 * Create a ModelContext with a specific dialect.
 * For MySQL/PostgreSQL/SQLite the dialect is used for SQL generation;
 * the actual PDO connection is always SQLite for test reliability.
 */
function createModelTestContextWithDialect(string $dialectName): ModelContext {
    $dbConfig = match ($dialectName) {
        'mysql' => [
            'driver' => DbDriver::MySQL,
            'hostname' => '127.0.0.1',
            'database' => 'test',
            'port' => 3306,
        ],
        'postgresql' => [
            'driver' => DbDriver::PostgreSQL,
            'hostname' => '127.0.0.1',
            'database' => 'test',
            'port' => 5432,
        ],
        'sqlite' => [
            'driver' => DbDriver::SQLite,
            'database' => ':memory:',
        ],
        'sqlserver' => [
            'driver' => DbDriver::SQLServer,
            'hostname' => '127.0.0.1',
            'database' => 'test',
        ],
        default => throw new InvalidArgumentException("Unknown dialect: {$dialectName}"),
    };

    $config = ConfigRepository::fromArray([
        'db' => [
            'default' => [
                'driver' => DbDriver::SQLite,
                'database' => ':memory:',
            ],
            'mysql' => $dbConfig,
            'postgresql' => $dbConfig,
            'sqlite' => $dbConfig,
            'sqlserver' => $dbConfig,
        ],
        'settings' => ['strictQueries' => false],
    ]);

    $connections = new ConnectionManager($config);

    // For SQLite dialects, create the table on the connection
    if (in_array($dialectName, ['sqlite'], true)) {
        $pdo = $connections->getConnection();
        $pdo->exec('CREATE TABLE lock_test (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL)');
    }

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
