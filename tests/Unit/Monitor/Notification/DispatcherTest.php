<?php

declare(strict_types=1);

use Mammu\Monitor\Config;
use Mammu\Monitor\Notification\Dispatcher;
use Mammu\Monitor\Notification\Notification;
use Mammu\Monitor\Notification\NotifierInterface;
use Mammu\Monitor\Notification\ThrottleInterface;

function makeNotification(string $fingerprint = 'fp-1'): Notification {
    return new Notification(
        reasons: ['status'],
        requestId: 'req-123',
        route: '/api/orders',
        method: 'POST',
        status: 500,
        durationMs: 42.5,
        env: 'test',
        release: '1.0.0',
        userId: null,
        exceptions: [],
        externalErrors: [],
        fingerprint: $fingerprint,
        occurredAt: new DateTimeImmutable('2026-12-07T22:00:00Z'),
    );
}

it('returns empty entries when notifiers are not configured and filters disabled ones', function (): void {
    $empty = new Dispatcher(Config::fromArray([]));
    expect($empty->entries())->toBe([]);

    $dispatcher = new Dispatcher(Config::fromArray([
        'notifiers' => [
            'disabledOne' => [
                'channel' => 'log',
                'enabled' => false,
            ],
            'activeOne' => [
                'channel' => 'webhook',
                'webhook_url' => 'https://example.test/hook',
                'throttle_seconds' => 120,
                'headers' => ['X-Custom' => 'val'],
                'when' => ['status_gte' => 500],
            ],
        ],
    ]));

    $entries = $dispatcher->entries();
    expect($entries)->toHaveKey('activeOne');
    expect($entries)->not->toHaveKey('disabledOne');
    expect($entries['activeOne']['webhookUrl'])->toBe('https://example.test/hook');
    expect($entries['activeOne']['throttleSeconds'])->toBe(120);
    expect($entries['activeOne']['headers'])->toBe(['X-Custom' => 'val']);
});

it('matches entries by rules and ignores malformed rules without throwing', function (): void {
    $dispatcher = new Dispatcher(Config::fromArray([
        'notifiers' => [
            'serverErrors' => [
                'channel' => 'log',
                'when' => ['statusGte' => 500],
            ],
            'clientErrors' => [
                'channel' => 'log',
                'when' => ['routes' => ['/only-this']],
            ],
            'broken' => [
                'channel' => 'log',
                'when' => ['statusGte' => 'not-an-int'],
            ],
        ],
    ]));

    $matched = $dispatcher->matching($dispatcher->entries(), ['status' => 503]);
    expect(array_keys($matched))->toBe(['serverErrors']);
});

it('applies throttle, passes suppressed count, and isolates failing notifiers', function (): void {
    $received = [];
    $throttle = new class () implements ThrottleInterface {
        /** @var list<array{key: string, seconds: int}> */
        public array $calls = [];
        public ?int $nextResult = 3;

        public function acquire(string $key, int $seconds): ?int {
            $this->calls[] = ['key' => $key, 'seconds' => $seconds];

            return $this->nextResult;
        }
    };

    $dispatcher = new Dispatcher(Config::fromArray([
        'notifiers' => [
            'failing' => [
                'callback' => static function (): void {
                    throw new RuntimeException('boom');
                },
                'throttleSeconds' => 60,
            ],
            'working' => [
                'callback' => static function (Notification $n) use (&$received): void {
                    $received[] = $n;
                },
                'throttleSeconds' => 60,
            ],
        ],
    ]), $throttle);

    $entries = $dispatcher->entries();
    $dispatcher->send($entries, makeNotification('fp-abc'));

    expect($received)->toHaveCount(1);
    expect($received[0]->suppressed)->toBe(3);
    expect($throttle->calls)->toBe([
        ['key' => 'failing|fp-abc', 'seconds' => 60],
        ['key' => 'working|fp-abc', 'seconds' => 60],
    ]);

    // When throttle returns null, notifier is not called.
    $throttle->nextResult = null;
    $dispatcher->send($entries, makeNotification('fp-abc'));
    expect($received)->toHaveCount(1);
});

it('caches class notifiers per instance and clears them on reset', function (): void {
    $notifierClass = new class () implements NotifierInterface {
        public static int $constructions = 0;

        /** @param array<string, mixed> $options */
        public function __construct(public readonly array $options = []) {
            self::$constructions++;
        }

        public function notify(Notification $notification): void {
        }
    };
    $className = $notifierClass::class;
    $className::$constructions = 0;

    $throttle = new class () implements ThrottleInterface {
        public function acquire(string $key, int $seconds): ?int {
            return 0;
        }
    };

    $dispatcher = new Dispatcher(Config::fromArray([
        'notifiers' => [
            'custom' => [
                'class' => $className,
                'throttleSeconds' => 0,
            ],
        ],
    ]), $throttle);

    $entries = $dispatcher->entries();
    $dispatcher->send($entries, makeNotification());
    $dispatcher->send($entries, makeNotification());
    expect($className::$constructions)->toBe(1);

    $dispatcher->reset();
    $dispatcher->send($entries, makeNotification());
    expect($className::$constructions)->toBe(2);
});
