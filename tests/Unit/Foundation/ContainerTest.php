<?php

declare(strict_types=1);

use Mammu\Foundation\Container;
use Mammu\Runtime\ResettableInterface;

it('supports transient, singleton, and scoped lifecycles with resettable cleanup', function (): void {
    $container = new Container();

    $container->bind('transient', static fn (): stdClass => new stdClass());
    $container->singleton('singleton', static fn (): stdClass => new stdClass());

    $scopedService = new class () implements ResettableInterface {
        public bool $wasReset = false;

        public function reset(): void {
            $this->wasReset = true;
        }
    };
    $container->scoped('scoped', static fn (): object => clone $scopedService);

    expect($container->make('transient'))->not->toBe($container->make('transient'))
        ->and($container->make('singleton'))->toBe($container->make('singleton'));

    $firstScoped = $container->make('scoped');
    expect($container->make('scoped'))->toBe($firstScoped);

    $container->resetScoped();
    expect($firstScoped->wasReset)->toBeTrue()
        ->and($container->make('scoped'))->not->toBe($firstScoped);
});

it('detects circular dependencies clearly', function (): void {
    $container = new Container();
    $container->bind('a', static fn (Container $c): object => $c->make('b'));
    $container->bind('b', static fn (Container $c): object => $c->make('a'));

    expect(fn (): object => $container->make('a'))
        ->toThrow(RuntimeException::class, 'Circular dependency detected');
});
