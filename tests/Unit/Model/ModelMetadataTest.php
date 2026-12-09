<?php

declare(strict_types=1);

use Mammu\Model\MetadataCache;
use Mammu\Model\Model;
use Tests\Fixtures\Models\PlainClassFixture;
use Tests\Fixtures\Models\ProductFixture;
use Tests\Fixtures\Models\SoftDeleteNoteFixture;
use Tests\Fixtures\Models\UserFixture;

beforeEach(fn () => MetadataCache::clear());

it('reads table, database and column metadata from attributes', function (): void {
    expect(Model::getTable(UserFixture::class))->toBe('users')
        ->and(Model::getDatabase(UserFixture::class))->toBe('default')
        ->and(MetadataCache::getTable(ProductFixture::class))->toBe('products')
        ->and(MetadataCache::getColumnMap(UserFixture::class))->toMatchArray([
            'id' => 'id',
            'name' => 'name',
            'email' => 'email',
            'role' => 'role',
            'createdAt' => 'created_at',
            'updatedAt' => 'updated_at',
        ])
        ->and(MetadataCache::getColumnByProp(UserFixture::class, 'createdAt'))->toBe('created_at')
        ->and(MetadataCache::getColumnByProp(UserFixture::class, 'missing'))->toBeFalse();
});

it('resolves the reverse map, property plan and primary keys', function (): void {
    $plan = MetadataCache::getPropertyPlan(UserFixture::class);
    $byProp = array_column($plan, null, 'prop');

    expect(MetadataCache::getPropByColumn(UserFixture::class, 'created_at'))->toBe('createdAt')
        ->and(MetadataCache::getPropByColumn(UserFixture::class, 'nope'))->toBeFalse()
        ->and($byProp['createdAt'])->toBe([
            'prop' => 'createdAt',
            'hasColumn' => true,
            'column' => 'created_at',
            'static' => false,
        ])
        ->and(MetadataCache::getPrimaryKey(UserFixture::class))->toBe(['id'])
        ->and(MetadataCache::getPrimaryKeyProperties(UserFixture::class))->toBe(['id']);
});

it('reads types, nullability, standards, enums and soft delete markers', function (): void {
    expect(MetadataCache::getColumnType(UserFixture::class, 'name'))->toBe('VARCHAR(255) NOT NULL')
        ->and(MetadataCache::getColumnType(UserFixture::class, 'role'))->toBeNull()
        ->and(MetadataCache::isNullable(UserFixture::class, 'name'))->toBeFalse()
        ->and(MetadataCache::isNullable(UserFixture::class, 'role'))->toBeTrue()
        ->and(MetadataCache::getDefaultValue(UserFixture::class, 'role'))->toBe('member')
        ->and(MetadataCache::getDefaultValue(UserFixture::class, 'token'))->toBe('UUIDV7')
        ->and(MetadataCache::hasAttribute(UserFixture::class, 'createdAt', 'ColumnCreatedDate'))->toBeTrue()
        ->and(MetadataCache::hasAttribute(UserFixture::class, 'createdAt', 'ColumnDeletedDate'))->toBeFalse()
        ->and(MetadataCache::hasAttribute(UserFixture::class, 'missing', 'Column'))->toBeFalse()
        ->and(MetadataCache::getSoftDeleteProp(SoftDeleteNoteFixture::class))->toBe('deletedAt')
        ->and(MetadataCache::getSoftDeleteProp(UserFixture::class))->toBeNull();
});

it('clears one class without affecting the others', function (): void {
    expect(MetadataCache::getTable(UserFixture::class))->toBe('users')
        ->and(MetadataCache::getTable(ProductFixture::class))->toBe('products');

    MetadataCache::clearCache(UserFixture::class);

    expect(MetadataCache::getTable(UserFixture::class))->toBe('users')
        ->and(MetadataCache::getTable(ProductFixture::class))->toBe('products');

    MetadataCache::clearCache();

    expect(MetadataCache::getColumnMap(UserFixture::class))->not->toBeEmpty();
});

it('throws for a class without a #[Table] attribute', function (): void {
    expect(fn () => Model::getTable(PlainClassFixture::class))->toThrow(RuntimeException::class);
});
