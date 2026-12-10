<?php

declare(strict_types=1);

use Mammu\Model\MetadataCache;
use Mammu\Model\ModelContext;
use Tests\Fixtures\Models\ProductFixture;
use Tests\Fixtures\Models\SoftDeleteNoteFixture;
use Tests\Fixtures\Models\UserFixture;

beforeEach(fn () => MetadataCache::clear());

it('creates, finds, updates and deletes models', function (): void {
    $context = createModelTestContext();

    try {
        $user = new UserFixture();
        $user->name = 'Alice';
        $user->email = 'alice@example.com';

        $result = $user->create();
        expect($result->success)->toBeTrue()
            ->and($user->id)->toBe(1)
            ->and($user->role)->toBe('member');

        $found = UserFixture::findById(1);
        expect($found)->toBeInstanceOf(UserFixture::class)
            ->and($found->name)->toBe('Alice')
            ->and($found->email)->toBe('alice@example.com');

        expect(UserFixture::find()->andWhere(['name' => 'Alice'])->one())->toBeInstanceOf(UserFixture::class)
            ->and(UserFixture::find()->count())->toBe(1)
            ->and(UserFixture::find()->exist())->toBeTrue()
            ->and(UserFixture::find()->sum('id'))->toBe(1.0);

        $user->name = 'Alice Updated';
        expect($user->save())->toBe(1)
            ->and(UserFixture::findById(1)?->name)->toBe('Alice Updated');

        $all = UserFixture::find()->orderBy('id', 'DESC')->all();
        expect($all)->toBeArray()->toHaveCount(1);

        expect($user->delete())->toBeTrue()
            ->and(UserFixture::find()->count())->toBe(0)
            ->and(UserFixture::find()->all())->toBe([]);
    } finally {
        shutdownModelTestContext($context);
    }
});

it('soft deletes models and filters them from queries', function (): void {
    $context = createModelTestContext();

    try {
        $note = new SoftDeleteNoteFixture();
        $note->title = 'Draft';

        $noteResult = $note->create();
        expect($noteResult->success)->toBeTrue()
            ->and(SoftDeleteNoteFixture::find()->all())->toHaveCount(1);

        expect($note->delete())->toBe(1)
            ->and(SoftDeleteNoteFixture::find()->all())->toBe([])
            ->and(SoftDeleteNoteFixture::find()->count())->toBe(0);

        $rows = $context->read->raw('SELECT * FROM notes');
        expect($rows)->toHaveCount(1)
            ->and($rows[0]['deleted_at'])->not->toBeNull();
    } finally {
        shutdownModelTestContext($context);
    }
});

it('supports joins, aliases and array hydration', function (): void {
    $context = createModelTestContext();

    try {
        $user = new UserFixture();
        $user->name = 'Alice';
        $user->email = 'alice@example.com';
        $user->create();

        $product = new ProductFixture();
        $product->userId = (int) $user->id;
        $product->title = 'Widget';
        $product->price = 19.9;
        $product->create();

        $rows = ProductFixture::find()
            ->alias('p')
            ->innerJoin([UserFixture::class, 'u'], 'u.id = p.userId')
            ->andWhere(['p.title' => 'Widget'])
            ->fields(['p.title', 'u.name'])
            ->asArray()
            ->all();

        expect($rows)->toHaveCount(1)
            ->and($rows[0]['title'])->toBe('Widget')
            ->and($rows[0]['name'])->toBe('Alice');

        $grouped = UserFixture::find()
            ->alias('u')
            ->leftJoinAndSelect([ProductFixture::class, 'p'], 'products', 'p.userId = u.id')
            ->asArray()
            ->all();

        expect($grouped)->toHaveCount(1)
            ->and($grouped[0]['name'])->toBe('Alice')
            ->and($grouped[0]['products'])->toHaveCount(1)
            ->and($grouped[0]['products'][0]['title'])->toBe('Widget');
    } finally {
        shutdownModelTestContext($context);
    }
});

it('accepts numeric strings for page and items per page, as received from the query string', function (): void {
    $context = createModelTestContext();

    try {
        foreach (['Alice', 'Bob', 'Carol'] as $name) {
            $user = new UserFixture();
            $user->name = $name;
            $user->email = strtolower($name) . '@example.com';
            $user->create();
        }

        $page = UserFixture::find()->orderBy('id', 'ASC')->paginator('2', '2');

        expect($page['itens'])->toHaveCount(1)
            ->and($page['itens'][0]['name'])->toBe('Carol')
            ->and($page['paginator']['pages']['atual'])->toBe(2);
    } finally {
        shutdownModelTestContext($context);
    }
});

it('paginates results and exposes debug information without dumping', function (): void {
    $context = createModelTestContext();

    try {
        foreach (['Alice', 'Bob', 'Carol'] as $name) {
            $user = new UserFixture();
            $user->name = $name;
            $user->email = strtolower($name) . '@example.com';
            $user->create();
        }

        $page = UserFixture::find()->orderBy('id', 'ASC')->paginator(2, 2);

        expect($page['itens'])->toHaveCount(1)
            ->and($page['itens'][0]['name'])->toBe('Carol')
            ->and($page['paginator']['itens']['total'])->toBe(3)
            ->and($page['paginator']['pages']['hasBefore'])->toBeTrue()
            ->and($page['paginator']['pages']['hasAfter'])->toBeFalse();

        $query = UserFixture::find()->andWhere(['id' => 1]);
        expect($query->debug())->toHaveKeys(['sql', 'params', 'database'])
            ->and(fn () => $query->dump())->toThrow(RuntimeException::class);
    } finally {
        shutdownModelTestContext($context);
    }
});

it('assigns values and exposes model helpers', function (): void {
    $context = createModelTestContext();

    try {
        $user = new UserFixture();
        $user->assign(['name' => 'Alice', 'email' => 'alice@example.com']);
        expect($user->getName())->toBe('Alice')
            ->and($user->setName('Bob'))->toBe($user)
            ->and($user->name)->toBe('Bob')
            ->and($user->hasError())->toBeFalse();

        $user->create();
        expect($user->getTableName())->toBe('users')
            ->and($user->toArray())->toHaveKeys(['id', 'name', 'email', 'role', 'token'])
            ->and($user->getColumnsForTable())->toHaveCount(7)
            ->and($user->getColunsForTable())->toHaveCount(7)
            ->and($user->getPrimarysKeys())->toBe(['id']);

        expect(fn () => $user->unknownMethod())->toThrow(BadMethodCallException::class);
    } finally {
        shutdownModelTestContext($context);
    }
});

it('keeps ModelContext resettable between simulated requests', function (): void {
    $context = createModelTestContext();

    try {
        $user = new UserFixture();
        $user->name = 'Alice';
        $user->email = 'alice@example.com';
        $user->create();

        expect(ModelContext::current())->toBe($context);

        $context->connections->beginTransaction();
        expect($context->connections->inTransaction())->toBeTrue();

        $context->reset();

        expect($context->connections->inTransaction())->toBeFalse()
            ->and(UserFixture::find()->count())->toBe(1);
    } finally {
        shutdownModelTestContext($context);
    }
});
