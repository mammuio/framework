<?php

declare(strict_types=1);

use Mammu\Database\ConnectionManager;
use Mammu\Database\Create;
use Mammu\Database\Delete;
use Mammu\Database\Read;
use Mammu\Database\Update;
use Mammu\Enum\DbDriver;
use Mammu\Foundation\ConfigRepository;
use Mammu\Model\Attributes\Column;
use Mammu\Model\Attributes\ColumnCreatedDate;
use Mammu\Model\Attributes\Database;
use Mammu\Model\Attributes\Generated;
use Mammu\Model\Attributes\PrimaryKey;
use Mammu\Model\Attributes\Table;
use Mammu\Model\Attributes\Type;
use Mammu\Model\MetadataCache;
use Mammu\Model\Model;
use Mammu\Model\ModelContext;
use Mammu\Model\ModelTrait;
use Mammu\Model\QueryBuilder;

#[Table('users')]
#[Database('default')]
class TestUser extends Model {
    use ModelTrait;

    #[PrimaryKey]
    #[Generated]
    #[Column('id')]
    public ?int $id = null;

    #[Column('name')]
    public ?string $name = null;

    #[Column('created_at')]
    #[Type('timestamp')]
    #[ColumnCreatedDate]
    public mixed $createdAt = null;
}

function makeModelContext(): ModelContext {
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
    $pdo->exec('CREATE TABLE users (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL, created_at TEXT NULL)');

    $context = new ModelContext($config, $connections, new Read($connections), new Create($connections), new Update($connections), new Delete($connections));
    ModelContext::setCurrent($context);

    return $context;
}

it('caches metadata and resolves table/columns/primary key', function (): void {
    MetadataCache::clear();
    $context = makeModelContext();

    expect(Model::getTable(TestUser::class))->toBe('users')
        ->and(Model::getDatabase(TestUser::class))->toBe('default')
        ->and(MetadataCache::getPrimaryKey(TestUser::class))->toBe(['id'])
        ->and(MetadataCache::getColumnByProp(TestUser::class, 'name'))->toBe('name')
        ->and(MetadataCache::getPropByColumn(TestUser::class, 'name'))->toBe('name');

    $context->reset();
});

it('builds and executes basic model queries', function (): void {
    $context = makeModelContext();

    $user = new TestUser();
    $user->name = 'Alice';
    $result = $user->create($context);
    expect($result->success)->toBeTrue()
        ->and($user->id)->toBe(1);

    $found = TestUser::find(null, $context)->andWhere(['id' => 1])->one();
    expect($found)->toBeObject()
        ->and($found->name)->toBe('Alice');

    $all = TestUser::find(null, $context)->orderBy('id', 'DESC')->all();
    expect($all)->toBeArray()->toHaveCount(1);

    $count = TestUser::find(null, $context)->count();
    expect($count)->toBe(1);

    $context->reset();
});

it('resolves class/property references in QueryBuilder', function (): void {
    $context = makeModelContext();
    $builder = new QueryBuilder(TestUser::class, null, ['driver' => DbDriver::SQLite, 'database' => ':memory:', 'strictQueries' => false], false);

    $sql = $builder->finalize($builder->compileField(TestUser::class . '.name'));
    expect($sql)->toContain('"users"."name"');

    $builder->addAndWhere([TestUser::class . '.id' => 1]);
    $query = $builder->writeQuery();
    expect($query)->toContain('WHERE')
        ->and($query)->toContain('"users"."id"');

    $context->reset();
});

it('does not dump and exposes debug payload', function (): void {
    $context = makeModelContext();
    $query = TestUser::find(null, $context)->andWhere(['id' => 1]);

    expect($query->debug())->toHaveKeys(['sql', 'params', 'database']);

    expect(fn () => $query->dump())->toThrow(RuntimeException::class);

    $context->reset();
});

// ---- CP-07-T03: PK não gerada em create ----

#[Table('supplied_pk_users')]
#[Database('default')]
class SuppliedPkUser extends Model {
    use ModelTrait;

    #[PrimaryKey]
    #[Column('user_id')]
    public ?string $userId = null;

    #[Column('name')]
    public ?string $name = null;
}

#[Table('products')]
#[Database('default')]
class ProductFixtureForCreate extends Model {
    use ModelTrait;

    #[PrimaryKey]
    #[Generated]
    #[Column('product_id')]
    public ?int $productId = null;

    #[Column('title')]
    public ?string $title = null;
}

#[Table('order_items')]
#[Database('default')]
class CompositeKeyModel extends Model {
    use ModelTrait;

    #[PrimaryKey]
    #[Column('order_id')]
    public ?int $orderId = null;

    #[PrimaryKey]
    #[Column('item_seq')]
    public ?int $itemSeq = null;

    #[Column('quantity')]
    public ?int $quantity = null;
}

#[Table('empty_pk')]
#[Database('default')]
class EmptyPkModel extends Model {
    use ModelTrait;

    #[PrimaryKey]
    #[Generated]
    #[Column('id')]
    public ?int $id = null;
}

it('preserves supplied integer primary key in create', function (): void {
    MetadataCache::clear();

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
    $pdo->exec('CREATE TABLE supplied_pk_users (user_id TEXT PRIMARY KEY, name TEXT)');

    $context = new ModelContext($config, $connections, new Read($connections), new Create($connections), new Update($connections), new Delete($connections));
    ModelContext::setCurrent($context);

    $user = new SuppliedPkUser();
    $user->userId = 'USR-42';
    $user->name = 'Bob';
    $result = $user->create($context);

    expect($result->success)->toBeTrue()
        ->and($user->userId)->toBe('USR-42');

    $found = SuppliedPkUser::find(null, $context)->andWhere(['user_id' => 'USR-42'])->one();
    expect($found)->toBeObject()->and($found->name)->toBe('Bob');

    $context->reset();
});

it('preserves supplied string primary key in create', function (): void {
    MetadataCache::clear();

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
    $pdo->exec('CREATE TABLE supplied_pk_users (user_id TEXT PRIMARY KEY, name TEXT)');

    $context = new ModelContext($config, $connections, new Read($connections), new Create($connections), new Update($connections), new Delete($connections));
    ModelContext::setCurrent($context);

    $user = new SuppliedPkUser();
    $user->userId = '';
    $user->name = 'Charlie';
    $result = $user->create($context);

    // Empty string is a valid (though unusual) value; should not be discarded.
    expect($result->success)->toBeTrue();

    $context->reset();
});

it('handles composite primary keys without lastInsertId', function (): void {
    MetadataCache::clear();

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
    $pdo->exec('CREATE TABLE order_items (order_id INTEGER, item_seq INTEGER, quantity INTEGER, PRIMARY KEY (order_id, item_seq))');

    $context = new ModelContext($config, $connections, new Read($connections), new Create($connections), new Update($connections), new Delete($connections));
    ModelContext::setCurrent($context);

    $item = new CompositeKeyModel();
    $item->orderId = 100;
    $item->itemSeq = 1;
    $item->quantity = 5;
    $result = $item->create($context);

    expect($result->success)->toBeTrue();

    $found = CompositeKeyModel::find(null, $context)->andWhere(['order_id' => 100, 'item_seq' => 1])->one();
    expect($found)->toBeObject()->and($found->quantity)->toBe(5);

    $context->reset();
});

it('populates the correct property when generated PK differs from id', function (): void {
    MetadataCache::clear();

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
    $pdo->exec('CREATE TABLE products (product_id INTEGER PRIMARY KEY AUTOINCREMENT, title TEXT)');

    $context = new ModelContext($config, $connections, new Read($connections), new Create($connections), new Update($connections), new Delete($connections));
    ModelContext::setCurrent($context);

    $product = new ProductFixtureForCreate();
    $product->title = 'Widget';
    $result = $product->create($context);

    expect($result->success)->toBeTrue()
        ->and($product->productId)->toBe(1)
        ->and((int) $result->identity)->toBe(1);

    $context->reset();
});

it('returns failure for empty insert payload', function (): void {
    MetadataCache::clear();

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
    $pdo->exec('CREATE TABLE empty_pk (id INTEGER PRIMARY KEY AUTOINCREMENT)');

    $context = new ModelContext($config, $connections, new Read($connections), new Create($connections), new Update($connections), new Delete($connections));
    ModelContext::setCurrent($context);

    $model = new EmptyPkModel();
    $result = $model->create($context);

    expect($result->success)->toBeFalse();

    $context->reset();
});

it('rolls back transaction and does not persist on failure', function (): void {
    MetadataCache::clear();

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
    $pdo->exec('CREATE TABLE users (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL, created_at TEXT NULL)');

    $context = new ModelContext($config, $connections, new Read($connections), new Create($connections), new Update($connections), new Delete($connections));
    ModelContext::setCurrent($context);

    $pdo->beginTransaction();

    $user = new TestUser();
    $user->name = 'Eve';
    $user->create($context);

    expect($user->id)->toBe(1);

    // Rollback
    $pdo->rollBack();
    $count = TestUser::find(null, $context)->count();
    expect($count)->toBe(0);

    $context->reset();
});

it('tracks generated PK properties via MetadataCache', function (): void {
    expect(MetadataCache::getGeneratedPrimaryKeyProperties(TestUser::class))->toBe(['id'])
        ->and(MetadataCache::getGeneratedPrimaryKeyProperties(SuppliedPkUser::class))->toBeEmpty()
        ->and(MetadataCache::getGeneratedPrimaryKeyProperties(ProductFixtureForCreate::class))->toBe(['productId']);
});

it('isolation between executions: no state leakage', function (): void {
    MetadataCache::clear();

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
    $pdo->exec('CREATE TABLE users (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL, created_at TEXT NULL)');

    $context = new ModelContext($config, $connections, new Read($connections), new Create($connections), new Update($connections), new Delete($connections));
    ModelContext::setCurrent($context);

    $user1 = new TestUser();
    $user1->name = 'First';
    $user1->create($context);
    expect($user1->id)->toBe(1);

    $user2 = new TestUser();
    $user2->name = 'Second';
    $user2->create($context);
    expect($user2->id)->toBe(2)
        ->and($user1->id)->toBe(1); // First user id should not be affected

    $context->reset();
});
