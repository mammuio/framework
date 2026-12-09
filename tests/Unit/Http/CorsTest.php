<?php

declare(strict_types=1);

use Mammu\Http\Cors;

it('resolves CORS preflight and credential headers accurately', function (): void {
    $config = [
        'origins' => ['https://app.example.com'],
        'credentials' => true,
        'max_age' => 1200,
        'expose_headers' => ['X-Request-Id'],
    ];

    $preflight = Cors::resolve($config, 'https://app.example.com', 'OPTIONS', 'POST');

    expect($preflight['preflight'])->toBeTrue()
        ->and($preflight['headers']['Access-Control-Allow-Origin'])->toBe('https://app.example.com')
        ->and($preflight['headers']['Access-Control-Allow-Credentials'])->toBe('true')
        ->and($preflight['headers']['Access-Control-Max-Age'])->toBe('1200')
        ->and($preflight['headers']['Access-Control-Expose-Headers'])->toBe('X-Request-Id');

    $denied = Cors::resolve($config, 'https://evil.example.com', 'GET');
    expect($denied)->toBe(['headers' => [], 'preflight' => false]);
});

it('appends exposed header without case-insensitive duplicates', function (): void {
    $updated = Cors::withExposedHeader(['expose_headers' => ['X-Request-Id']], 'x-request-id');
    expect($updated['exposeHeaders'])->toBe(['X-Request-Id']);

    $updated = Cors::withExposedHeader($updated, 'X-Trace-Id');
    expect($updated['exposeHeaders'])->toBe(['X-Request-Id', 'X-Trace-Id']);
});
