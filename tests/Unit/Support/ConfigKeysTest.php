<?php

declare(strict_types=1);

use Mammu\Support\ConfigKeys;

it('converts snake_case keys to camelCase and leaves others intact', function (): void {
    expect(ConfigKeys::camelKey('raw_days'))->toBe('rawDays')
        ->and(ConfigKeys::camelKey('max_retry_attempts'))->toBe('maxRetryAttempts')
        ->and(ConfigKeys::camelKey('alreadyCamel'))->toBe('alreadyCamel')
        ->and(ConfigKeys::camelKey('UPPER_CASE'))->toBe('UPPER_CASE');
});

it('gives camelCase precedence over snake_case and respects skipped subtrees', function (): void {
    $input = [
        'raw_days' => 7,
        'rawDays' => 30,
        'nested_config' => [
            'enable_cache' => true,
        ],
        'custom_payload' => [
            'snake_key' => 'preserved',
        ],
    ];

    $normalized = ConfigKeys::camelize($input, ['customPayload']);

    expect($normalized['rawDays'])->toBe(30)
        ->and($normalized)->not->toHaveKey('raw_days')
        ->and($normalized['nestedConfig']['enableCache'])->toBeTrue()
        ->and($normalized['customPayload']['snake_key'])->toBe('preserved');
});
