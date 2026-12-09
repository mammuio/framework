<?php

declare(strict_types=1);

use Mammu\Foundation\ConfigRepository;
use Mammu\Monitor\Config;

it('is disabled when the monitor settings are missing', function (): void {
    expect(Config::fromArray([])->enabled())->toBeFalse();
});

it('applies the documented defaults', function (): void {
    $config = Config::fromArray(['enabled' => true]);

    expect($config->get('sample.normal'))->toBe(0.1)
        ->and($config->get('slowMs.request'))->toBe(1000)
        ->and($config->get('slowMs.query'))->toBe(200)
        ->and($config->get('maxEventsPerRequest'))->toBe(200)
        ->and($config->get('retention.rawDays'))->toBe(7)
        ->and($config->get('retention.aggregateDays'))->toBe(90)
        ->and($config->get('breaker.failures'))->toBe(3)
        ->and($config->get('breaker.cooldownSeconds'))->toBe(300)
        ->and($config->get('connectTimeout'))->toBe(1)
        ->and($config->get('exposeRequestId'))->toBeTrue()
        ->and($config->get('storeUser'))->toBeTrue()
        ->and($config->get('userIdProperty'))->toBe('id')
        ->and($config->get('autoMigrate'))->toBeFalse()
        ->and($config->get('storeExceptionMessage'))->toBeTrue()
        ->and($config->database())->toBe('default');
});

it('merges nested overrides and keeps sibling defaults', function (): void {
    $config = Config::fromArray(['enabled' => true, 'slowMs' => ['query' => 50]]);

    expect($config->get('slowMs.query'))->toBe(50)
        ->and($config->get('slowMs.request'))->toBe(1000)
        ->and($config->get('breaker.failures'))->toBe(3);
});

it('clamps the normal sampling rate', function (mixed $input, float $expected): void {
    $config = Config::fromArray(['enabled' => true, 'sample' => ['normal' => $input]]);

    expect($config->sampleNormal())->toBe($expected);
})->with([
    [0, 0.0],
    [1.5, 1.0],
    [-1, 0.1],
    ['abc', 0.1],
    [0.25, 0.25],
]);

it('reads settings.monitor from the config repository', function (): void {
    $repository = new ConfigRepository([
        'settings' => ['monitor' => ['enabled' => true, 'database' => 'monitor']],
    ]);

    $config = Config::fromRepository($repository);

    expect($config->enabled())->toBeTrue()
        ->and($config->database())->toBe('monitor');
});

it('ignores a non-array settings subtree', function (mixed $value): void {
    $repository = new ConfigRepository(['settings' => ['monitor' => $value]]);
    $config = Config::fromRepository($repository);

    expect($config->enabled())->toBeFalse()
        ->and($config->get('slowMs.query'))->toBe(200);
})->with(['text', true]);

it('keeps nested defaults when a section is overridden by a scalar', function (string $key, mixed $value): void {
    $config = Config::fromArray(['enabled' => true, $key => $value]);

    expect($config->get('slowMs.query'))->toBe(200)
        ->and($config->get('breaker.failures'))->toBe(3)
        ->and($config->get('retention.rawDays'))->toBe(7);
})->with([
    ['slowMs', 5],
    ['breaker', true],
    ['retention', null],
]);

it('accepts legacy snake_case keys', function (): void {
    $config = Config::fromArray([
        'enabled' => true,
        'sample' => ['normal' => 0.5],
        'slow_ms' => ['query' => 75],
    ]);

    expect($config->get('slowMs.query'))->toBe(75)
        ->and($config->get('slow_ms.query'))->toBe(75)
        ->and($config->sampleNormal())->toBe(0.5);
});

it('can disable exception message storage', function (): void {
    $config = Config::fromArray(['enabled' => true, 'storeExceptionMessage' => false]);

    expect($config->get('storeExceptionMessage'))->toBeFalse();
});
