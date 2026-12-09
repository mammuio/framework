<?php

declare(strict_types=1);

use Mammu\Operations\AlertEvaluator;
use Mammu\Operations\AlertRule;
use Mammu\Operations\InMemoryAuditLog;
use Mammu\Operations\OperationsAuthorizer;
use Mammu\Operations\OperationsException;
use Mammu\Operations\OperationsService;
use Mammu\Realtime\InMemoryRealtimeTransport;
use Mammu\Realtime\RealtimeManager;

it('rejects operations when module is disabled', function (): void {
    $service = new OperationsService(
        enabled: false,
        authorizer: new OperationsAuthorizer(),
        auditLog: new InMemoryAuditLog(),
    );

    expect(fn () => $service->overview('admin-1', ['*']))
        ->toThrow(OperationsException::class, 'disabled');
});

it('denies cross-tenant or unauthorized operations and records audit entry', function (): void {
    $audit = new InMemoryAuditLog();
    $service = new OperationsService(
        enabled: true,
        authorizer: new OperationsAuthorizer(),
        auditLog: $audit,
    );

    expect(fn () => $service->overview('user-1', ['operations.overview'], actorTenantId: 't1', targetTenantId: 't2'))
        ->toThrow(OperationsException::class, 'not authorized');

    expect($audit->entries())->toHaveCount(1)
        ->and($audit->entries()[0]->result)->toBe('denied')
        ->and($audit->entries()[0]->tenantId)->toBe('t2');
});

it('executes registered commands and rejects unknown commands', function (): void {
    $audit = new InMemoryAuditLog();
    $realtime = new RealtimeManager(new InMemoryRealtimeTransport());
    $service = new OperationsService(
        enabled: true,
        authorizer: new OperationsAuthorizer(),
        auditLog: $audit,
        realtime: $realtime,
    );

    $service->registerCommand('queue.retry', fn (array $args): array => ['retried' => $args['id'] ?? null]);

    $overview = $service->overview('admin-1', ['*']);
    expect($overview['realtime']['driver'])->toBe('in_memory')
        ->and($overview['registeredCommands'])->toBe(['queue.retry']);

    $result = $service->executeCommand('queue.retry', 'admin-1', ['*'], ['id' => 'job-42'], reason: 'manual retry');
    expect($result)->toBe(['retried' => 'job-42'])
        ->and($audit->entries())->toHaveCount(2)
        ->and($audit->entries()[1]->result)->toBe('executed')
        ->and($audit->entries()[1]->reason)->toBe('manual retry');

    expect(fn () => $service->executeCommand('shell.exec', 'admin-1', ['*']))
        ->toThrow(OperationsException::class, 'not registered');
});

it('evaluates alerts with cooldown deduplication to prevent storms', function (): void {
    $evaluator = new AlertEvaluator();
    $rule = new AlertRule(id: 'queue.backlog', metric: 'pending_jobs', threshold: 100.0, cooldownSeconds: 300, severity: 'critical');

    $below = $evaluator->evaluate($rule, 50.0, now: 1000);
    expect($below->triggered)->toBeFalse()
        ->and($below->suppressedByCooldown)->toBeFalse();

    $first = $evaluator->evaluate($rule, 120.0, now: 1010);
    expect($first->triggered)->toBeTrue()
        ->and($first->suppressedByCooldown)->toBeFalse();

    $suppressed = $evaluator->evaluate($rule, 150.0, now: 1100);
    expect($suppressed->triggered)->toBeFalse()
        ->and($suppressed->suppressedByCooldown)->toBeTrue();

    $afterCooldown = $evaluator->evaluate($rule, 130.0, now: 1311);
    expect($afterCooldown->triggered)->toBeTrue();
});
