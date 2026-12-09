<?php

declare(strict_types=1);

use Mammu\Foundation\ConfigRepository;
use Mammu\Foundation\Container;
use Mammu\Monitor\Config as MonitorConfig;
use Mammu\Monitor\Monitor;
use Mammu\Runtime\Application;
use Tests\Fixtures\Monitor\SpySink;

beforeEach(function (): void {
    $this->server = $_SERVER;
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_SERVER['REQUEST_TIME_FLOAT'] = microtime(true);
    unset($_SERVER['HTTP_X_REQUEST_ID'], $_SERVER['HTTP_ACCESS_CONTROL_REQUEST_METHOD']);
    $this->sink = new SpySink();
});

afterEach(function (): void {
    $_SERVER = $this->server;
});

function monitoredApplication(SpySink $sink): Application {
    $monitor = new Monitor(
        MonitorConfig::fromArray(['enabled' => true, 'sample' => ['normal' => 1]]),
        [],
        $sink,
        null,
        null,
        null,
        null,
        static function (): void {
            // Do not end the client response inside a test run.
        },
        'testing',
    );

    return new Application(new ConfigRepository(), new Container(), null, $monitor);
}

it('flushes one request row per managed run and keeps runs isolated', function (): void {
    $app = monitoredApplication($this->sink);
    $responses = [];

    $app->run(static fn (): array => ['body' => 'first', 'status' => 201, 'headers' => []], function (array $response) use (&$responses): void {
        $responses[] = $response;
    });
    $app->run(static fn (): array => ['body' => 'second', 'status' => 200, 'headers' => []], function (array $response) use (&$responses): void {
        $responses[] = $response;
    });

    expect($this->sink->calls)->toBe(2)
        ->and($this->sink->batches[0]['requests'][0]['status'])->toBe(201)
        ->and($this->sink->batches[0]['requests'][0]['request_id'])
        ->not->toBe($this->sink->batches[1]['requests'][0]['request_id'])
        ->and($app->monitor()->requestId())->toBeNull();
});

it('records the uncaught exception and the 500 response', function (): void {
    $app = monitoredApplication($this->sink);

    $app->run(static function (): never {
        throw new RuntimeException('managed failure');
    }, static function (): void {
        // Swallow the emitted response; the monitor owns the assertions.
    });

    $batch = $this->sink->batches[0];

    expect($batch['requests'][0]['status'])->toBe(500)
        ->and($batch['exceptions'][0]['exception_class'])->toBe(RuntimeException::class)
        ->and($batch['exceptions'][0]['message'])->toBe('managed failure');
});

it('does not flush when the monitor is disabled', function (): void {
    $monitor = new Monitor(MonitorConfig::fromArray(['enabled' => false]), [], $this->sink);
    $app = new Application(new ConfigRepository(), new Container(), null, $monitor);

    $app->run(static fn (): string => 'ok', static function (): void {
        // Nothing to emit for this test.
    });

    expect($this->sink->calls)->toBe(0);
});
