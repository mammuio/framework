<?php

declare(strict_types=1);

use Mammu\Monitor\Config;
use Mammu\Monitor\Monitor;
use RuntimeException;
use Tests\Fixtures\Monitor\SpySink;

function externalMonitor(SpySink $sink): Monitor {
    return new Monitor(
        Config::fromArray(['enabled' => true, 'sample' => ['normal' => 1]]),
        [],
        $sink,
        null,
        null,
        null,
        null,
        null,
        'testing',
    );
}

beforeEach(function (): void {
    $this->server = $_SERVER;
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_SERVER['REQUEST_TIME_FLOAT'] = microtime(true);
    unset($_SERVER['HTTP_X_REQUEST_ID'], $_SERVER['HTTP_ACCESS_CONTROL_REQUEST_METHOD']);
});

afterEach(function (): void {
    $_SERVER = $this->server;
});

it('records known external kinds and rejects unknown ones', function (): void {
    $monitor = externalMonitor(new SpySink());
    $monitor->boot();

    foreach (['http', 'mail', 'storage', 'listener', 'cache'] as $kind) {
        $monitor->external($kind, 'api.example.com', 10.0, 200);
    }

    $monitor->external('unknown', 'api.example.com', 10.0, 200);
    $monitor->external('HTTP', 'api.example.com', -1.0, 200);

    $events = $monitor->events();

    expect($events['external'])->toHaveCount(5)
        ->and($events['external'][0]['kind'])->toBe('http');
});

it('replaces invalid targets and clamps durations', function (): void {
    $monitor = externalMonitor(new SpySink());
    $monitor->boot();

    $monitor->external('http', '', 10.0, 200);
    $monitor->external('http', "bad\xff", 10.0, 200);
    $monitor->external('http', 'api.example.com', INF, 200);
    $monitor->external('http', 'api.example.com', 1.0e12, 200);

    $events = $monitor->events();

    expect($events['external'][0]['target'])->toBe('(invalid)')
        ->and($events['external'][1]['target'])->toBe('(invalid)')
        ->and($events['external'])->toHaveCount(3)
        ->and($events['external'][2]['duration_ms'])->toBe(99999999.99);
});

it('writes external rows with the request identity', function (): void {
    $sink = new SpySink();
    $monitor = externalMonitor($sink);
    $monitor->boot();
    $requestId = $monitor->requestId();

    $monitor->external('http', 'api.example.com', 12.5, 201);
    $monitor->flush(200, 0.0);

    $row = $sink->batches[0]['external'][0];

    expect($row['request_id'])->toBe($requestId)
        ->and($row['kind'])->toBe('http')
        ->and($row['target'])->toBe('api.example.com')
        ->and($row['duration_ms'])->toBe(12.5)
        ->and($row['status'])->toBe(201);
});

it('measures external calls with start and end', function (): void {
    $monitor = externalMonitor(new SpySink());
    $monitor->boot();

    $start = $monitor->externalStart();
    $monitor->externalEnd($start, 'mail', 'smtp.example.com', 250);

    $external = $monitor->events()['external'][0];

    expect($external['kind'])->toBe('mail')
        ->and($external['target'])->toBe('smtp.example.com')
        ->and($external['status'])->toBe(250)
        ->and($external['duration_ms'])->toBeGreaterThanOrEqual(0.0);
});

it('returns the call result and records a successful status', function (): void {
    $monitor = externalMonitor(new SpySink());
    $monitor->boot();

    $result = $monitor->trackExternal('http', 'api.example.com', static fn (): string => 'ok');

    expect($result)->toBe('ok')
        ->and($monitor->events()['external'][0]['status'])->toBe(200);
});

it('extracts the status from the result when a callback is provided', function (): void {
    $monitor = externalMonitor(new SpySink());
    $monitor->boot();

    $monitor->trackExternal(
        'http',
        'api.example.com',
        static fn (): array => ['status' => 503],
        static fn (array $result): mixed => $result['status'],
    );

    expect($monitor->events()['external'][0]['status'])->toBe(503);
});

it('records a failed tracked call and rethrows the original exception', function (): void {
    $monitor = externalMonitor(new SpySink());
    $monitor->boot();
    $exception = new RuntimeException('network down');

    try {
        $monitor->trackExternal('http', 'api.example.com', static fn (): mixed => throw $exception);
        $this->fail('The exception was not rethrown.');
    } catch (RuntimeException $caught) {
        expect($caught)->toBe($exception);
    }

    expect($monitor->events()['external'][0]['status'])->toBeNull();
});

it('returns the call directly when the monitor is disabled', function (): void {
    $monitor = new Monitor(Config::fromArray(['enabled' => false]), [], new SpySink());

    expect($monitor->trackExternal('http', 'api.example.com', static fn (): string => 'ok'))->toBe('ok')
        ->and($monitor->externalStart())->toBeNull();
});
