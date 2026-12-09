<?php

declare(strict_types=1);

use Mammu\Monitor\Notification\Rules;

/**
 * @param array<string, mixed> $overrides
 * @return array<string, mixed>
 */
function ruleFacts(array $overrides = []): array {
    return array_replace([
        'executionKind' => 'http',
        'status' => 200,
        'method' => 'GET',
        'route' => '/v1/users/{id:int}',
        'env' => 'prd',
        'hasException' => false,
        'hasFatal' => false,
        'hasExternalError' => false,
        'slowRequest' => false,
        'slowQuery' => false,
        'slowExternal' => false,
    ], $overrides);
}

it('applies the default triggers when when has no trigger', function (): void {
    expect(Rules::matches([], ruleFacts(['status' => 500])))->toBeTrue()
        ->and(Rules::matches([], ruleFacts(['status' => 404])))->toBeFalse()
        ->and(Rules::matches([], ruleFacts(['hasFatal' => true])))->toBeTrue();
});

it('supports statusGte and an explicit status list', function (): void {
    expect(Rules::matches(['statusGte' => 400], ruleFacts(['status' => 404])))->toBeTrue()
        ->and(Rules::matches(['statusGte' => 500], ruleFacts(['status' => 404])))->toBeFalse()
        ->and(Rules::matches(['statuses' => [401, 403]], ruleFacts(['status' => 403])))->toBeTrue()
        ->and(Rules::matches(['statuses' => [401, 403]], ruleFacts(['status' => 404])))->toBeFalse();
});

it('triggers on exceptions even with a successful status', function (): void {
    expect(Rules::matches(['exceptions' => true], ruleFacts(['hasException' => true])))->toBeTrue()
        ->and(Rules::matches(['exceptions' => true], ruleFacts(['status' => 500])))->toBeFalse();
});

it('triggers on slow and external flags', function (): void {
    expect(Rules::matches(['slowRequest' => true], ruleFacts(['slowRequest' => true])))->toBeTrue()
        ->and(Rules::matches(['slowQuery' => true], ruleFacts(['slowQuery' => true])))->toBeTrue()
        ->and(Rules::matches(['slowExternal' => true], ruleFacts(['slowExternal' => true])))->toBeTrue()
        ->and(Rules::matches(['externalErrors' => true], ruleFacts(['hasExternalError' => true])))->toBeTrue()
        ->and(Rules::matches(['externalErrors' => true], ruleFacts()))->toBeFalse();
});

it('filters by route glob, ignoreRoute, method and environment', function (): void {
    expect(Rules::matches(['routes' => ['/v1/users/*'], 'statusGte' => 500], ruleFacts(['status' => 500])))
        ->toBeTrue()
        ->and(Rules::matches(['routes' => ['/v1/payments/*'], 'statusGte' => 500], ruleFacts(['status' => 500])))
        ->toBeFalse()
        ->and(Rules::matches(['ignoreRoutes' => ['/v1/health*'], 'statusGte' => 500], ruleFacts(['status' => 500, 'route' => '/v1/health'])))
        ->toBeFalse()
        ->and(Rules::matches(['methods' => ['post'], 'statusGte' => 500], ruleFacts(['status' => 500])))
        ->toBeFalse()
        ->and(Rules::matches(['methods' => ['get'], 'statusGte' => 500], ruleFacts(['status' => 500])))
        ->toBeTrue()
        ->and(Rules::matches(['environments' => ['dev'], 'statusGte' => 500], ruleFacts(['status' => 500])))
        ->toBeFalse();
});

it('never fires an HTTP rule for a CLI execution', function (): void {
    $facts = ruleFacts(['executionKind' => 'command', 'executionFailed' => true]);

    expect(Rules::matches(['statusGte' => 500], $facts))->toBeFalse()
        ->and(Rules::matches(['executionKinds' => ['command'], 'executionFailed' => true], $facts))->toBeTrue();
});

it('uses execution triggers and command filters for CLI facts', function (): void {
    $facts = ruleFacts([
        'executionKind' => 'command',
        'command' => 'app:backup',
        'executionFailed' => true,
        'executionCancelled' => false,
    ]);

    expect(Rules::matches(['executionKinds' => ['command'], 'executionFailed' => true], $facts))->toBeTrue()
        ->and(Rules::matches(['executionKinds' => ['command'], 'executionCancelled' => true], $facts))->toBeFalse()
        ->and(Rules::matches(['executionKinds' => ['command'], 'commands' => ['app:*'], 'executionFailed' => true], $facts))->toBeTrue()
        ->and(Rules::matches(['executionKinds' => ['command'], 'commands' => ['app:other'], 'executionFailed' => true], $facts))->toBeFalse()
        ->and(Rules::matches(['executionKinds' => ['command'], 'jobs' => ['app:*'], 'executionFailed' => true], $facts))->toBeFalse();
});

it('applies job triggers to job facts', function (): void {
    $facts = ruleFacts([
        'executionKind' => 'job',
        'job' => 'report',
        'executionFailed' => false,
        'slowJob' => true,
    ]);

    expect(Rules::matches(['executionKinds' => ['job'], 'slowJob' => true], $facts))->toBeTrue()
        ->and(Rules::matches(['executionKinds' => ['job'], 'jobs' => ['rep*'], 'slowJob' => true], $facts))->toBeTrue()
        ->and(Rules::matches(['executionKinds' => ['job'], 'commands' => ['rep*'], 'slowJob' => true], $facts))->toBeFalse();
});

it('requires explicit opt-in for command and job alerts', function (): void {
    expect(Rules::matches(['executionFailed' => true], ruleFacts([
        'executionKind' => 'command', 'executionFailed' => true,
    ])))->toBeFalse()
        ->and(Rules::matches(['slowJob' => true], ruleFacts([
            'executionKind' => 'job', 'slowJob' => true,
        ])))->toBeFalse();
});
