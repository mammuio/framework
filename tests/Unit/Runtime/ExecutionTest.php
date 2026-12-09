<?php

declare(strict_types=1);

use Mammu\Runtime\Execution;
use Mammu\Runtime\RequestScope;
use Mammu\Runtime\ResettableInterface;

it('restores env, resets resettables, and clears active execution across consecutive runs', function (): void {
    $execution = new Execution();
    $service = new class () implements ResettableInterface {
        public int $resetCount = 0;

        public function reset(): void {
            $this->resetCount++;
        }
    };
    $execution->registerResettable($service);

    $originalEnv = $_ENV;
    $result = $execution->run(function () use ($execution): string {
        expect(Execution::current())->toBe($execution);
        $_ENV['REQUEST_LEAK'] = 'should_not_persist';

        $scoped = new class () implements ResettableInterface {
            public bool $reset = false;

            public function reset(): void {
                $this->reset = true;
            }
        };
        $execution->registerScopedResettable($scoped);

        return 'ok';
    });

    expect($result)->toBe('ok')
        ->and(Execution::current())->toBeNull()
        ->and(RequestScope::active())->toBeFalse()
        ->and($service->resetCount)->toBe(1)
        ->and($_ENV)->toBe($originalEnv);
});

it('throws RuntimeException when cleanup fails so workers retire safely', function (): void {
    $execution = new Execution();
    $broken = new class () implements ResettableInterface {
        public function reset(): void {
            throw new RuntimeException('Broken cleanup');
        }
    };
    $execution->registerResettable($broken);

    expect(fn (): mixed => $execution->run(static fn (): string => 'ok'))
        ->toThrow(RuntimeException::class, 'Worker state could not be cleaned up');
    expect(Execution::current())->toBeNull();
});
