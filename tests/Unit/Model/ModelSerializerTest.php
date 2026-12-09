<?php

declare(strict_types=1);

use Mammu\Model\MetadataCache;
use Mammu\Model\Model;
use Mammu\Support\Uuid;
use Tests\Fixtures\Models\UserFixture;

beforeEach(fn () => MetadataCache::clear());

it('serializes fields applying standards, created/updated dates and excluding primary keys', function (): void {
    $user = new UserFixture();
    $user->name = 'Alice';
    $user->email = 'alice@example.com';

    $fields = Model::serializeFields($user, true);

    expect($fields)->not->toHaveKey('id')
        ->and($fields['name'])->toBe('Alice')
        ->and($fields['email'])->toBe('alice@example.com')
        ->and($fields['role'])->toBe('member')
        ->and(Uuid::isV7((string) $fields['token']))->toBeTrue()
        ->and($fields['created_at'])->not->toBeNull()
        ->and($fields['updated_at'])->not->toBeNull();

    expect($user->role)->toBe('member')
        ->and($user->createdAt)->toBe($fields['created_at']);
});

it('rejects non-nullable fields that are empty', function (): void {
    $user = new UserFixture();
    $user->email = 'missing-name@example.com';

    expect(fn () => Model::serializeFields($user, true))
        ->toThrow(RuntimeException::class, "Field 'name' cannot be null");
});

it('hydrates rows into model objects and arrays', function (): void {
    $row = [
        'id' => 7,
        'name' => 'Bob',
        'email' => 'bob@example.com',
        'created_at' => '2026-01-02 03:04:05',
    ];

    $model = Model::serializeData(UserFixture::class, $row);
    expect($model)->toBeInstanceOf(UserFixture::class)
        ->and($model->id)->toBe(7)
        ->and($model->name)->toBe('Bob')
        ->and($model->createdAt)->toBe('2026-01-02 03:04:05')
        ->and($model->role)->toBeNull();

    $array = Model::serializeData(UserFixture::class, $row, true);
    expect($array)->toBe([
        'id' => 7,
        'name' => 'Bob',
        'email' => 'bob@example.com',
        'createdAt' => '2026-01-02 03:04:05',
    ]);
});
