<?php

declare(strict_types=1);

use Mammu\Ai\HttpClient;

it('refuses to call the network when offline', function (): void {
    $called = false;
    $client = new HttpClient(offline: true, transport: static function () use (&$called): array {
        $called = true;

        return ['status' => 200, 'body' => '{}'];
    });

    expect(fn () => $client->postJson('https://api.test/x', []))->toThrow(RuntimeException::class, 'disabled')
        ->and($called)->toBeFalse();
});

it('retries 429, 5xx and transport errors with backoff, then succeeds', function (): void {
    $responses = [['status' => 503, 'body' => ''], 'boom', ['status' => 429, 'body' => ''], ['status' => 200, 'body' => '{"ok":true}']];
    $sleeps = [];
    $client = new HttpClient(
        maxAttempts: 4,
        backoffMilliseconds: 100,
        transport: static function () use (&$responses): array {
            $next = array_shift($responses);
            if ($next === 'boom') {
                throw new RuntimeException('HTTP transport error: reset');
            }

            return $next;
        },
        sleep: static function (int $ms) use (&$sleeps): void {
            $sleeps[] = $ms;
        },
    );

    expect($client->postJson('https://api.test/x', ['a' => 1]))->toBe(['ok' => true])
        ->and($sleeps)->toBe([100, 200, 400]);
});

it('does not retry client errors, gives up after maxAttempts and enforces HTTPS', function (): void {
    $calls = 0;
    $client = new HttpClient(maxAttempts: 2, sleep: static fn (int $ms) => null, transport: static function () use (&$calls): array {
        $calls++;

        return ['status' => $calls === 1 ? 400 : 500, 'body' => ''];
    });
    expect(fn () => $client->request('GET', 'https://api.test'))->toThrow(RuntimeException::class, 'HTTP 400')
        ->and($calls)->toBe(1);

    $calls = 0;
    $always500 = new HttpClient(maxAttempts: 2, sleep: static fn (int $ms) => null, transport: static function () use (&$calls): array {
        $calls++;

        return ['status' => 500, 'body' => ''];
    });
    expect(fn () => $always500->request('GET', 'https://api.test'))->toThrow(RuntimeException::class, 'HTTP 500')
        ->and($calls)->toBe(2)
        ->and(fn () => $always500->request('GET', 'http://api.test'))->toThrow(RuntimeException::class, 'HTTPS');
});
