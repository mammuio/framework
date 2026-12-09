<?php

declare(strict_types=1);

namespace Tests\Unit\Model;

use InvalidArgumentException;
use LogicException;
use Mammu\Database\ConnectionManager;
use Mammu\Database\Create;
use Mammu\Database\Delete;
use Mammu\Database\Read;
use Mammu\Database\Update;
use Mammu\Enum\DbDriver;
use Mammu\Foundation\ConfigRepository;
use Mammu\Model\Attributes\Column;
use Mammu\Model\Attributes\ColumnDeletedDate;
use Mammu\Model\Attributes\Database;
use Mammu\Model\Attributes\PrimaryKey;
use Mammu\Model\Attributes\Table;
use Mammu\Model\Attributes\Type;
use Mammu\Model\MetadataCache;
use Mammu\Model\Model;
use Mammu\Model\ModelContext;
use Mammu\Model\ModelTrait;

#[Table('counters')]
#[Database('default')]
class CounterFixture extends Model {
    use ModelTrait;

    #[PrimaryKey]
    #[Column('id')]
    public ?int $id = null;

    #[Column('balance')]
    public int|float $balance = 0;

    #[Column('views')]
    public int $views = 0;

    #[Column('deleted_date')]
    #[ColumnDeletedDate]
    #[Type('timestamp')]
    public ?int $deletedDate = null;
}

#[Table('accounts')]
#[Database('default')]
class AccountFixture extends Model {
    use ModelTrait;

    #[PrimaryKey]
    #[Column('id')]
    public ?int $id = null;

    #[Column('name')]
    public ?string $name = null;

    #[Column('balance')]
    public int|float $balance = 0;
}

function makeAtomicContext(): ModelContext {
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
    $pdo->exec('CREATE TABLE counters (id INTEGER PRIMARY KEY AUTOINCREMENT, balance REAL NOT NULL DEFAULT 0, views INTEGER NOT NULL DEFAULT 0, deleted_date INTEGER NULL)');
    $pdo->exec('CREATE TABLE accounts (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL, balance REAL NOT NULL DEFAULT 0)');

    $context = new ModelContext($config, $connections, new Read($connections), new Create($connections), new Update($connections), new Delete($connections));
    ModelContext::setCurrent($context);

    return $context;
}

// ---- Basic increment / decrement ----

it('increments a column atomically', function (): void {
    MetadataCache::clear();
    $context = makeAtomicContext();

    $account = new AccountFixture();
    $account->name = 'Alice';
    $account->balance = 100;
    $account->create($context);

    $result = AccountFixture::find(null, $context)
        ->andWhere(['id' => 1])
        ->increment('balance', 25);

    expect($result)->toBe(1);

    $updated = AccountFixture::find(null, $context)->andWhere(['id' => 1])->one();
    expect((int) ((float) $updated->balance))->toBe(125);

    $context->reset();
});

it('decrements a column atomically', function (): void {
    MetadataCache::clear();
    $context = makeAtomicContext();

    $account = new AccountFixture();
    $account->name = 'Bob';
    $account->balance = 100;
    $account->create($context);

    $result = AccountFixture::find(null, $context)
        ->andWhere(['id' => 1])
        ->decrement('balance', 30);

    expect($result)->toBe(1);

    $updated = AccountFixture::find(null, $context)->andWhere(['id' => 1])->one();
    expect((int) ((float) $updated->balance))->toBe(70);

    $context->reset();
});

it('increments with default amount of 1', function (): void {
    MetadataCache::clear();
    $context = makeAtomicContext();

    $counter = new CounterFixture();
    $counter->balance = 0;
    $counter->views = 0;
    $counter->create($context);

    $result = CounterFixture::find(null, $context)
        ->andWhere(['id' => 1])
        ->increment('views');

    expect($result)->toBe(1);

    $updated = CounterFixture::find(null, $context)->andWhere(['id' => 1])->one();
    expect($updated->views)->toBe(1);

    $context->reset();
});

// ---- Conditional updates ----

it('returns zero when condition is not met', function (): void {
    MetadataCache::clear();
    $context = makeAtomicContext();

    $account = new AccountFixture();
    $account->name = 'Charlie';
    $account->balance = 50;
    $account->create($context);

    $result = AccountFixture::find(null, $context)
        ->andWhere(['id' => 1])
        ->andWhere(['balance', '=', 999])
        ->increment('balance', 10);

    expect($result)->toBe(0);

    // Balance should remain unchanged.
    $unchanged = AccountFixture::find(null, $context)->andWhere(['id' => 1])->one();
    expect((int) ((float) $unchanged->balance))->toBe(50);

    $context->reset();
});

it('supports conditional decrement for sufficient balance', function (): void {
    MetadataCache::clear();
    $context = makeAtomicContext();

    $account = new AccountFixture();
    $account->name = 'Diana';
    $account->balance = 100;
    $account->create($context);

    // Attempt to decrement 200 when balance is only 100 — condition not met.
    $result = AccountFixture::find(null, $context)
        ->andWhere(['id' => 1])
        ->andWhere(['balance', '>=', 200])
        ->decrement('balance', 50);

    expect($result)->toBe(0);

    $unchanged = AccountFixture::find(null, $context)->andWhere(['id' => 1])->one();
    expect((int) ((float) $unchanged->balance))->toBe(100);

    // Now succeed with a valid condition.
    $result2 = AccountFixture::find(null, $context)
        ->andWhere(['id' => 1])
        ->andWhere(['balance', '>=', 50])
        ->decrement('balance', 30);

    expect($result2)->toBe(1);

    $updated = AccountFixture::find(null, $context)->andWhere(['id' => 1])->one();
    expect((int) ((float) $updated->balance))->toBe(70);

    $context->reset();
});

// ---- Rollback ----

it('rollback prevents atomic update from persisting', function (): void {
    MetadataCache::clear();
    $context = makeAtomicContext();

    $account = new AccountFixture();
    $account->name = 'Eve';
    $account->balance = 100;
    $account->create($context);

    $pdo = $context->connections->getConnection();
    $pdo->beginTransaction();

    AccountFixture::find(null, $context)
        ->andWhere(['id' => 1])
        ->increment('balance', 50);

    $pdo->rollBack();

    $unchanged = AccountFixture::find(null, $context)->andWhere(['id' => 1])->one();
    expect((int) ((float) $unchanged->balance))->toBe(100);

    $context->reset();
});

// ---- Validation: negative / zero amount ----

it('rejects zero increment amount', function (): void {
    MetadataCache::clear();
    $context = makeAtomicContext();

    AccountFixture::find(null, $context)
        ->andWhere(['id' => 1])
        ->increment('balance', 0);
})->throws(InvalidArgumentException::class, 'requires a positive amount');

it('rejects negative increment amount', function (): void {
    MetadataCache::clear();
    $context = makeAtomicContext();

    AccountFixture::find(null, $context)
        ->andWhere(['id' => 1])
        ->increment('balance', -5);
})->throws(InvalidArgumentException::class, 'requires a positive amount');

it('rejects negative decrement amount', function (): void {
    MetadataCache::clear();
    $context = makeAtomicContext();

    AccountFixture::find(null, $context)
        ->andWhere(['id' => 1])
        ->decrement('balance', -5);
})->throws(InvalidArgumentException::class, 'requires a positive amount');

// ---- Validation: unsafe query states ----

it('rejects increment with JOIN', function (): void {
    MetadataCache::clear();
    $context = makeAtomicContext();

    AccountFixture::find(null, $context)
        ->leftJoin('accounts', 'accounts.id = accounts.id')
        ->andWhere(['id' => 1])
        ->increment('balance', 10);
})->throws(InvalidArgumentException::class, 'does not support JOINs');

it('rejects increment with LIMIT', function (): void {
    MetadataCache::clear();
    $context = makeAtomicContext();

    AccountFixture::find(null, $context)
        ->andWhere(['id' => 1])
        ->limit(1)
        ->increment('balance', 10);
})->throws(InvalidArgumentException::class, 'does not support LIMIT');

it('rejects increment with OFFSET', function (): void {
    MetadataCache::clear();
    $context = makeAtomicContext();

    AccountFixture::find(null, $context)
        ->andWhere(['id' => 1])
        ->offset(0)
        ->increment('balance', 10);
})->throws(InvalidArgumentException::class, 'does not support OFFSET');

it('rejects increment without predicates', function (): void {
    MetadataCache::clear();
    $context = makeAtomicContext();

    AccountFixture::find(null, $context)->increment('balance', 10);
})->throws(LogicException::class);

// ---- Soft-delete preservation ----

it('preserves soft-delete filter on increment', function (): void {
    MetadataCache::clear();
    $context = makeAtomicContext();

    $counter = new CounterFixture();
    $counter->balance = 10;
    $counter->views = 5;
    $createResult = $counter->create($context);

    // Manually set the ID since create() does not populate it.
    $counter->id = (int) $createResult->identity;

    // Soft-delete the row.
    $counter->deletedDate = time();
    $counter->save($context);

    // Rebuild column map (MetadataCache::clear() wipes it).
    // Accessing getTable triggers repopulation.
    MetadataCache::getTable(CounterFixture::class);

    // Attempt to increment — should not affect soft-deleted rows.
    $result = CounterFixture::find(null, $context)
        ->andWhere(['id' => 1])
        ->increment('views', 100);

    expect($result)->toBe(0);

    // Views should remain unchanged.
    // Use direct DB check since find() applies soft-delete filter.
    $directRow = $context->connections->getConnection()
        ->query('SELECT views FROM counters WHERE id = 1')
        ->fetch();
    expect((int) ((float) ($directRow['views'] ?? null)))->toBe(5);

    $context->reset();
});

// ---- Float amounts ----

it('accepts float increment amount', function (): void {
    MetadataCache::clear();
    $context = makeAtomicContext();

    $counter = new CounterFixture();
    $counter->balance = 0;
    $counter->views = 0;
    $counter->create($context);

    $result = CounterFixture::find(null, $context)
        ->andWhere(['id' => 1])
        ->increment('balance', 2.5);

    expect($result)->toBe(1);

    $updated = CounterFixture::find(null, $context)->andWhere(['id' => 1])->one();
    expect((int) ((float) $updated->balance))->toBe(2);

    $context->reset();
});

// ---- Multiple rows affected ----

it('updates all matching rows and returns affected count', function (): void {
    MetadataCache::clear();
    $context = makeAtomicContext();

    $a = new AccountFixture();
    $a->name = 'X1';
    $a->balance = 10;
    $a->create($context);

    $b = new AccountFixture();
    $b->name = 'X2';
    $b->balance = 20;
    $b->create($context);

    $c = new AccountFixture();
    $c->name = 'X3';
    $c->balance = 30;
    $c->create($context);

    $result = AccountFixture::find(null, $context)
        ->andWhere(['balance', '>=', 10])
        ->increment('balance', 5);

    expect($result)->toBe(3);

    // Verify specific values.
    $x1 = AccountFixture::find(null, $context)->andWhere(['name' => 'X1'])->one();
    expect((int) ((float) $x1->balance))->toBe(15);

    $x3 = AccountFixture::find(null, $context)->andWhere(['name' => 'X3'])->one();
    expect((int) ((float) $x3->balance))->toBe(35);

    $context->reset();
});

// ---- Concurrent updates (simulated) ----

it('handles concurrent increments without loss', function (): void {
    MetadataCache::clear();
    $context = makeAtomicContext();

    $account = new AccountFixture();
    $account->name = 'Concurrent';
    $account->balance = 0;
    $account->create($context);

    // Simulate concurrent increments by executing multiple atomic updates.
    $pdo = $context->connections->getConnection();
    for ($i = 0; $i < 10; $i++) {
        AccountFixture::find(null, $context)
            ->andWhere(['id' => 1])
            ->increment('balance', 1);
    }

    $updated = AccountFixture::find(null, $context)->andWhere(['id' => 1])->one();
    expect((int) ((float) $updated->balance))->toBe(10);

    $context->reset();
});

// ---- Column mapping ----

it('maps property name to column correctly', function (): void {
    MetadataCache::clear();
    $context = makeAtomicContext();

    $counter = new CounterFixture();
    $counter->balance = 0;
    $counter->views = 0;
    $counter->create($context);

    // The column 'views' maps to property 'views'.
    $result = CounterFixture::find(null, $context)
        ->andWhere(['id' => 1])
        ->increment('views', 5);

    expect($result)->toBe(1);

    $updated = CounterFixture::find(null, $context)->andWhere(['id' => 1])->one();
    expect($updated->views)->toBe(5);

    $context->reset();
});

// ---- OrWhere support ----

it('supports orWhere predicates in atomic update', function (): void {
    MetadataCache::clear();
    $context = makeAtomicContext();

    $a = new AccountFixture();
    $a->name = 'OrA';
    $a->balance = 10;
    $a->create($context);

    $b = new AccountFixture();
    $b->name = 'OrB';
    $b->balance = 20;
    $b->create($context);

    $result = AccountFixture::find(null, $context)
        ->andWhere(['name' => 'OrA'])
        ->orWhere(['name' => 'OrB'])
        ->increment('balance', 100);

    expect($result)->toBe(2);

    $context->reset();
});
