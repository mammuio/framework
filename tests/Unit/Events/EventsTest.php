<?php

declare(strict_types=1);

namespace Tests\Unit\Events;

use InvalidArgumentException;
use LogicException;
use Mammu\Events\Context;
use Mammu\Events\Definition;
use Mammu\Events\Dispatcher;
use Mammu\Events\Listener;
use Mammu\Events\Registry;
use Mammu\Foundation\ConfigRepository;
use Mammu\Queue\Registry as JobRegistry;
use PDO;
use stdClass;

it('dispatches synchronous events in priority order with isolated event reconstruction', function (): void {
    $registry = new Registry();
    $registry->register(new Definition(
        'user.created',
        1,
        stdClass::class,
        static fn (object $event): array => ['id' => $event->id],
        static function (array $payload): object {
            $obj = new stdClass();
            $obj->id = $payload['id'];

            return $obj;
        },
        static fn (array $payload): bool => is_int($payload['id'] ?? null),
    ));

    $order = [];
    $registry->listen(new Listener(
        'audit.log',
        'user.created',
        1,
        static function (object $event) use (&$order): void {
            $order[] = 'audit:' . $event->id;
            $event->id = 999; // Mutation must not leak to next listener.
        },
        priority: 10,
    ));
    $registry->listen(new Listener(
        'welcome.email',
        'user.created',
        1,
        static function (object $event) use (&$order): void {
            $order[] = 'welcome:' . $event->id;
        },
        priority: 20,
    ));

    $dispatcher = new Dispatcher($registry, new JobRegistry());
    $event = new stdClass();
    $event->id = 42;

    $results = $dispatcher->dispatch($event);
    expect($results)->toBe([
        'welcome.email:1' => null,
        'audit.log:1' => null,
    ])->and($order)->toBe([
        'welcome:42',
        'audit:42',
    ]);
});

it('rejects disabled events and enforces dispatchAfterCommit outside transactions', function (): void {
    $registry = new Registry();
    $dispatcher = Dispatcher::fromRepository(
        $registry,
        new JobRegistry(),
        new ConfigRepository(['settings' => ['events' => ['enabled' => false]]]),
    );

    expect(fn () => $dispatcher->dispatch(new stdClass()))->toThrow(LogicException::class);

    $pdo = new PDO('sqlite::memory:');
    $pdo->beginTransaction();
    expect(fn () => $dispatcher->dispatchAfterCommit($pdo, new stdClass()))->toThrow(LogicException::class);
    $pdo->rollBack();
});

it('builds child event contexts preserving correlationId and setting causationId', function (): void {
    $parent = new Context();
    $child = $parent->child();

    expect($child->correlationId)->toBe($parent->correlationId)
        ->and($child->causationId)->toBe($parent->eventId)
        ->and($child->eventId)->not->toBe($parent->eventId);

    expect(fn () => new Context(eventId: 'invalid'))->toThrow(InvalidArgumentException::class);
});
