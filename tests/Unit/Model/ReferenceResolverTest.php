<?php

declare(strict_types=1);

use Mammu\Enum\DbDriver;
use Mammu\Model\MetadataCache;
use Mammu\Model\QueryBuilder;
use Mammu\Model\ReferenceResolver;
use Tests\Fixtures\Models\PlainClassFixture;
use Tests\Fixtures\Models\ProductFixture;
use Tests\Fixtures\Models\UserFixture;

beforeEach(fn () => MetadataCache::clear());

it('resolves entity prefixes by alias, class, short name and table', function (): void {
    $resolver = new ReferenceResolver(UserFixture::class);
    $resolver->register(ProductFixture::class, 'p');

    expect($resolver->entityFor('p')['class'] ?? null)->toBe(ProductFixture::class)
        ->and($resolver->entityFor(ProductFixture::class)['alias'] ?? null)->toBe('p')
        ->and($resolver->entityFor('ProductFixture')['alias'] ?? null)->toBe('p')
        ->and($resolver->entityFor('users')['class'] ?? null)->toBe(UserFixture::class)
        ->and($resolver->entityFor(null)['class'] ?? null)->toBe(UserFixture::class)
        ->and($resolver->entityFor('unknown_table'))->toBeNull()
        ->and($resolver->entityFor(PlainClassFixture::class))->toBeNull();
});

it('registers joins without requiring a model class', function (): void {
    $resolver = new ReferenceResolver(UserFixture::class);
    $resolver->register('external_table', 'e');

    expect($resolver->entityFor('e'))->toMatchArray([
        'class' => null,
        'table' => 'external_table',
        'alias' => 'e',
    ]);
});

it('translates bare property words and leaves SQL keywords and literals alone', function (): void {
    $resolver = new ReferenceResolver(UserFixture::class);

    expect($resolver->resolveFragment('createdAt IS NOT NULL'))
        ->toBe('users.created_at IS NOT NULL')
        ->and($resolver->resolveFragment("name = 'createdAt'"))
        ->toBe("name = 'createdAt'")
        ->and($resolver->resolveFragment('COUNT(*)'))
        ->toBe('COUNT(*)');
});

it('validates aliases', function (): void {
    expect(ReferenceResolver::assertAlias('valid_alias'))->toBe('valid_alias')
        ->and(fn () => ReferenceResolver::assertAlias('bad alias'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => ReferenceResolver::assertAlias(''))->toThrow(InvalidArgumentException::class);
});

it('throws for unknown classes and ambiguous prefixes in strict mode', function (): void {
    $resolver = new ReferenceResolver(UserFixture::class, true);
    $resolver->register(UserFixture::class, 'other');

    expect(fn () => $resolver->entityFor('Missing\\Thing'))
        ->toThrow(InvalidArgumentException::class)
        ->and(fn () => $resolver->entityFor(UserFixture::class))
        ->toThrow(InvalidArgumentException::class, 'Ambiguous');
});

it('is used by QueryBuilder for strict field resolution', function (): void {
    $builder = new QueryBuilder(UserFixture::class, null, ['driver' => DbDriver::SQLite, 'database' => ':memory:'], true);
    $builder->addAndWhere([UserFixture::class . '.unknownColumn', '=', 1]);

    expect(fn () => $builder->writeQuery())->toThrow(InvalidArgumentException::class);
});
