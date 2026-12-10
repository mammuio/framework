<?php

declare(strict_types=1);

use Mammu\Monitor\CircuitBreaker;
use Mammu\Monitor\Config;
use Mammu\Monitor\Monitor;
use RuntimeException;
use Tests\Fixtures\Monitor\SpySink;

function httpMonitor(SpySink $sink, array $settings = []): Monitor {
    $config = Config::fromArray(array_replace_recursive([
        'enabled' => true,
        'sample' => ['normal' => 1],
    ], $settings));

    return new Monitor($config, [], $sink, null, null, null, null, null, 'testing');
}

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

it('is a no-op when disabled', function (): void {
    $monitor = new Monitor(Config::fromArray(['enabled' => false]), [], $this->sink);

    $monitor->boot();
    $monitor->flush(200);

    expect($this->sink->calls)->toBe(0)
        ->and($monitor->requestId())->toBeNull()
        ->and($monitor->snapshot())->toBe([]);
});

it('accepts a valid incoming request id and replaces hostile ones', function (): void {
    $monitor = httpMonitor($this->sink);

    expect($monitor->resolveRequestId('abc-12345678'))->toBe('abc-12345678');

    foreach (["abc\r\nX: y", 'abc', str_repeat('a', 65), 'ábcdefgh12', "abcdefgh12\n"] as $incoming) {
        expect($monitor->resolveRequestId($incoming))->toMatch('/^[0-9a-f]{32}$/');
    }
});

it('writes the sampled request row with route, status and user context', function (): void {
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $monitor = httpMonitor($this->sink);

    $monitor->boot();
    $monitor->route('/users/{id}', 'POST', 2);
    $monitor->user(['id' => 42]);

    $requestId = $monitor->requestId();

    expect($requestId)->toMatch('/^[0-9a-f]{32}$/')
        ->and($monitor->responseHeaders())->toBe(['X-Request-Id' => $requestId]);

    $monitor->flush(201, 0.5);

    expect($this->sink->calls)->toBe(1);

    $row = $this->sink->batches[0]['requests'][0];

    expect($row['request_id'])->toBe($requestId)
        ->and($row['method'])->toBe('POST')
        ->and($row['route'])->toBe('/users/{id}')
        ->and($row['version'])->toBe(2)
        ->and($row['status'])->toBe(201)
        ->and($row['user_id'])->toBe('42')
        ->and($row['env'])->toBe('testing')
        ->and($row['sample_weight'])->toBe(1.0);
});

it('uses the incoming request id header when it is safe', function (): void {
    $_SERVER['HTTP_X_REQUEST_ID'] = 'req-12345678';
    $monitor = httpMonitor($this->sink);

    $monitor->boot();

    expect($monitor->requestId())->toBe('req-12345678');
});

it('drops sampled-out normal requests but keeps errors', function (): void {
    $settings = ['sample' => ['normal' => 0.1]];

    $normal = httpMonitor($this->sink, $settings);
    $normal->boot();
    $normal->flush(200, 0.5);

    expect($this->sink->calls)->toBe(0);

    $error = httpMonitor($this->sink, $settings);
    $error->boot();
    $error->flush(500, 0.5);

    expect($this->sink->calls)->toBe(1)
        ->and($this->sink->batches[0]['requests'][0]['status'])->toBe(500);
});

it('records and normalizes queries', function (): void {
    $monitor = httpMonitor($this->sink);
    $monitor->boot();
    $requestId = $monitor->requestId();

    $start = $monitor->queryStart();
    $monitor->queryEnd($start, 'SELECT * FROM users WHERE id = 5');
    $monitor->flush(200, 0.0);

    $query = $this->sink->batches[0]['queries'][0];

    expect($query['request_id'])->toBe($requestId)
        ->and($query['sql_text'])->toBe('SELECT * FROM users WHERE id = ?')
        ->and($query['sql_hash'])->toMatch('/^[0-9a-f]{40}$/')
        ->and($query['connection_name'])->toBe('default')
        ->and($query['duration_ms'])->toBeFloat();
});

it('deduplicates exception objects and describes them once', function (): void {
    $monitor = httpMonitor($this->sink);
    $exception = new RuntimeException('boom');
    $monitor->boot();

    $monitor->exception($exception);
    $monitor->exception($exception);
    $monitor->flush(500, 0.0);

    $exceptions = $this->sink->batches[0]['exceptions'];

    expect($exceptions)->toHaveCount(1)
        ->and($exceptions[0]['exception_class'])->toBe(RuntimeException::class)
        ->and($exceptions[0]['message'])->toBe('boom');
});

it('records fatal errors from the fatal provider', function (): void {
    $monitor = new Monitor(
        Config::fromArray(['enabled' => true, 'sample' => ['normal' => 1]]),
        [],
        $this->sink,
        null,
        null,
        null,
        static fn (): array => ['type' => E_ERROR, 'message' => 'fatal', 'file' => '/app/x.php', 'line' => 7],
        null,
        'testing',
    );

    $monitor->boot();
    $monitor->flush(200, 0.0);

    expect($this->sink->batches[0]['requests'][0]['status'])->toBe(500)
        ->and($this->sink->batches[0]['exceptions'][0]['exception_class'])->toBe('FatalError');
});

it('ignores CORS preflight requests', function (): void {
    $_SERVER['REQUEST_METHOD'] = 'OPTIONS';
    $_SERVER['HTTP_ACCESS_CONTROL_REQUEST_METHOD'] = 'GET';
    $monitor = httpMonitor($this->sink);

    $monitor->boot();
    $monitor->flush(204);

    expect($this->sink->calls)->toBe(0);
});

it('clears the request scope after flushing and supports a second request', function (): void {
    $monitor = httpMonitor($this->sink);

    $monitor->boot();
    $firstId = $monitor->requestId();
    $monitor->queryStart();
    $monitor->flush(200, 0.0);

    expect($monitor->requestId())->toBeNull()
        ->and($monitor->events()['queries'])->toBe([]);

    $monitor->boot();
    $secondId = $monitor->requestId();
    $monitor->flush(200, 0.0);

    expect($this->sink->calls)->toBe(2)
        ->and($secondId)->not->toBe($firstId);
});

it('opens the circuit breaker after repeated sink failures', function (): void {
    $directory = sys_get_temp_dir() . '/mammu-monitor-' . uniqid();
    mkdir($directory);

    try {
        $sink = new SpySink(new RuntimeException('database offline'));
        $monitor = new Monitor(
            Config::fromArray(['enabled' => true, 'sample' => ['normal' => 1], 'breaker' => ['failures' => 1]]),
            [],
            $sink,
            new CircuitBreaker('request-db', 1, 300, static fn (): int => 1000, $directory, false),
            null,
            null,
            null,
            null,
            'testing',
        );

        $monitor->boot();
        $monitor->flush(200, 0.0);

        $monitor->boot();
        $monitor->flush(200, 0.0);

        expect($sink->calls)->toBe(1);
    } finally {
        foreach (glob($directory . '/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($directory);
    }
});

it('does not throw when the sink fails', function (): void {
    $monitor = new Monitor(
        Config::fromArray(['enabled' => true, 'sample' => ['normal' => 1]]),
        [],
        new SpySink(new RuntimeException('offline')),
        null,
        null,
        null,
        null,
        null,
        'testing',
    );

    $monitor->boot();

    expect(fn (): mixed => $monitor->flush(200, 0.0))->not->toThrow(Throwable::class);
});

it('never records routes matching ignoreRoutes', function (): void {
    $monitor = httpMonitor($this->sink, ['ignoreRoutes' => ['system/monitor/*']]);

    $monitor->boot();
    $monitor->route('system/monitor/routes', 'GET', 1);
    $monitor->flush(200);

    expect($this->sink->calls)->toBe(0);

    $monitor = httpMonitor($this->sink, ['ignoreRoutes' => ['system/monitor/*']]);
    $monitor->boot();
    $monitor->route('event/{id}', 'GET', 1);
    $monitor->flush(200);

    expect($this->sink->calls)->toBe(1);
});
