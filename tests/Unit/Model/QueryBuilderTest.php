<?php

declare(strict_types=1);

use Mammu\Enum\DbDriver;
use Mammu\Model\MetadataCache;
use Mammu\Model\QueryBuilder;
use Tests\Fixtures\Models\ProductFixture;
use Tests\Fixtures\Models\SoftDeleteNoteFixture;
use Tests\Fixtures\Models\UserFixture;

/**
 * @return array<string, mixed>
 */
function queryBuilderConfig(): array {
    return [
        'driver' => DbDriver::SQLite,
        'database' => ':memory:',
    ];
}

beforeEach(fn () => MetadataCache::clear());

it('compiles associative conditions with bindings', function (): void {
    $builder = new QueryBuilder(UserFixture::class, null, queryBuilderConfig());
    $builder->addAndWhere([
        'name' => 'Ana',
        'createdAt' => null,
        'id' => [1, 2],
        'email' => [],
    ]);

    $sql = $builder->writeQuery();

    expect($sql)->toContain('"users"."name" = :')
        ->and($sql)->toContain('"users"."created_at" IS NULL')
        ->and($sql)->toContain('"users"."id" IN (')
        ->and($sql)->toContain('0=1')
        ->and(array_values((array) $builder->getParses()))->toBe(['Ana', 1, 2]);
});

it('groups OR conditions and keeps soft filters outside the OR', function (): void {
    $builder = new QueryBuilder(SoftDeleteNoteFixture::class, null, queryBuilderConfig());
    $builder->addAndWhere(['title' => 'a']);
    $builder->addOrWhere(['title' => 'b']);
    $builder->addSoftWhere('deleted_date', ['deletedAt', 'IS NULL']);

    $sql = $builder->writeQuery();

    expect($sql)->toContain('WHERE (("notes"."title" = :')
        ->and($sql)->toContain('AND "notes"."deleted_at" IS NULL')
        ->and(substr_count($sql, 'IS NULL'))->toBe(1);
});

it('rejects unsafe WHERE fragments and invalid operators', function (mixed $condition): void {
    $builder = new QueryBuilder(UserFixture::class, null, queryBuilderConfig());

    expect(fn () => $builder->addAndWhere($condition))->toThrow(InvalidArgumentException::class);
})->with([
    'semicolon' => ['name = 1; DROP TABLE users'],
    'line comment' => ['name = 1 -- rest'],
    'block comment' => ['name = 1 /* rest */'],
    'unknown operator' => [[UserFixture::class . '.name', 'XOR', 1]],
    'operator injection' => [[UserFixture::class . '.name', '= 1 OR 1=1 --', 1]],
    'between not a pair' => [[UserFixture::class . '.id', 'BETWEEN', [1]]],
]);

it('resolves aliases and delayed references regardless of call order', function (): void {
    $builder = new QueryBuilder(UserFixture::class, null, queryBuilderConfig(), true);
    $builder->addAndWhere(['p.title', '=', 'Widget']);
    $builder->setAlias('u');
    $builder->addInnerJoin([ProductFixture::class, 'p'], 'p.userId = u.id');
    $builder->setFields(['u.name', 'p.title']);

    $sql = $builder->writeQuery();

    expect($sql)->toContain('SELECT "u"."name", "p"."title" FROM "users" AS "u"')
        ->and($sql)->toContain('INNER JOIN "products" AS "p" ON p.user_id = u.id')
        ->and($sql)->toContain('WHERE "p"."title" = :');
});

it('isolates resolver state between cloned builders', function (): void {
    $original = new QueryBuilder(UserFixture::class, null, queryBuilderConfig());
    $clone = clone $original;

    $clone->setAlias('c');
    $clone->addInnerJoin([ProductFixture::class, 'p'], 'p.userId = c.id');

    expect($original->writeQuery())->not->toContain(' AS "c"')
        ->and($original->writeQuery())->not->toContain('products');
});

it('rejects invalid aliases and unknown properties in strict mode', function (): void {
    $builder = new QueryBuilder(UserFixture::class, null, queryBuilderConfig(), true);

    expect(fn () => $builder->setAlias('has space'))
        ->toThrow(InvalidArgumentException::class)
        ->and(fn () => $builder->setAlias('1abc'))
        ->toThrow(InvalidArgumentException::class);

    $builder->addAndWhere(['missingProperty', '=', 1]);
    expect(fn () => $builder->writeQuery())->toThrow(InvalidArgumentException::class, 'missingProperty');
});

it('keeps raw SQL words, literals and unknown prefixes unchanged', function (): void {
    $builder = new QueryBuilder(UserFixture::class, null, queryBuilderConfig());
    $builder->addAndWhere("createdAt IS NOT NULL AND name = 'users.createdAt' AND Nope\\Thing.x = 2");

    $sql = $builder->writeQuery();

    expect($sql)->toContain('users.created_at IS NOT NULL')
        ->and($sql)->toContain("name = 'users.createdAt'")
        ->and($sql)->toContain('Nope\\Thing.x = 2');
});

it('preserves whitespace inside quoted literals while collapsing SQL formatting', function (): void {
    $builder = new QueryBuilder(UserFixture::class, null, queryBuilderConfig());
    $builder->addAndWhere("name = 'a  b'");

    expect($builder->writeQuery())->toContain("name = 'a  b'");
});
