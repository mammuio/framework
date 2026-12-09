<?php

declare(strict_types=1);

use Mammu\Monitor\Config;
use Mammu\Monitor\Monitor;
use Mammu\Queue\JobContext;
use RuntimeException;
use Tests\Fixtures\Monitor\SpySink;

function executionMonitor(SpySink $sink, array $settings = []): Monitor {
    $config = Config::fromArray(array_replace_recursive([
        'enabled' => true,
        'executions' => ['enabled' => true],
        'jobs' => ['enabled' => true],
        'sample' => ['normal' => 1],
    ], $settings));

    return new Monitor($config, [], $sink, null, null, null, null, null, 'testing');
}

it('does not start an execution when executions are disabled', function (): void {
    $sink = new SpySink();
    $monitor = executionMonitor($sink, ['executions' => ['enabled' => false]]);

    expect($monitor->bootExecution('backup'))->toBeNull()
        ->and($monitor->executionId())->toBeNull();

    $monitor->finishExecution(0);

    expect($sink->calls)->toBe(0);
    $monitor->reset();
});

it('writes a successful execution row with correlation fields', function (): void {
    $sink = new SpySink();
    $monitor = executionMonitor($sink);

    $id = $monitor->bootExecution('backup', 'corr-12345678', null, 'req-12345678');

    expect($id)->toMatch('/^[0-9a-f]{32}$/')
        ->and($monitor->executionId())->toBe($id);

    $monitor->finishExecution(0, null, 0.5);

    $row = $sink->batches[0]['executions'][0];

    expect($row['execution_id'])->toBe($id)
        ->and($row['correlation_id'])->toBe('corr-12345678')
        ->and($row['origin_request_id'])->toBe('req-12345678')
        ->and($row['kind'])->toBe('command')
        ->and($row['name'])->toBe('backup')
        ->and($row['outcome'])->toBe('success')
        ->and($row['exit_code'])->toBe(0)
        ->and($row['env'])->toBe('testing')
        ->and($row['sample_weight'])->toBe(1.0);

    expect($monitor->executionId())->toBeNull();
});

it('records failures, exceptions and non-zero exit codes', function (): void {
    $sink = new SpySink();
    $monitor = executionMonitor($sink);
    $monitor->bootExecution('import');

    $monitor->finishExecution(2, new RuntimeException('broken'));

    $batch = $sink->batches[0];

    expect($batch['executions'][0]['outcome'])->toBe('failure')
        ->and($batch['executions'][0]['exit_code'])->toBe(2)
        ->and($batch['executionExceptions'][0]['exception_class'])->toBe(RuntimeException::class);
});

it('records cancellation explicitly', function (): void {
    $sink = new SpySink();
    $monitor = executionMonitor($sink);
    $monitor->bootExecution('sync');

    $monitor->executionCancelled();
    $monitor->finishExecution(130);

    expect($sink->batches[0]['executions'][0]['outcome'])->toBe('cancelled');
});

it('rejects invalid correlation identifiers', function (): void {
    $monitor = executionMonitor(new SpySink());

    expect(fn (): mixed => $monitor->bootExecution('backup', "bad\nid"))
        ->toThrow(InvalidArgumentException::class);

    $monitor->reset();
});

it('rejects a second active execution scope', function (): void {
    $monitor = executionMonitor(new SpySink());
    $monitor->bootExecution('first');

    expect(fn (): mixed => $monitor->bootExecution('second'))
        ->toThrow(LogicException::class);

    $monitor->reset();
});

it('records queries and external calls inside an execution', function (): void {
    $sink = new SpySink();
    $monitor = executionMonitor($sink);
    $monitor->bootExecution('report');

    $start = $monitor->queryStart();
    $monitor->queryEnd($start, 'SELECT count(*) FROM users');
    $monitor->external('storage', 'r2/putobject', 10.0, 200);

    $monitor->finishExecution(0, null, 0.5);

    $batch = $sink->batches[0];

    expect($batch['executionQueries'][0]['sql_text'])->toBe('SELECT count(*) FROM users')
        ->and($batch['executionExternal'][0]['target'])->toBe('r2/putobject')
        ->and($batch['executionQueries'][0]['execution_id'])->toBe($batch['executions'][0]['execution_id']);
});

it('preserves persisted job identity and isolates consecutive attempts', function (): void {
    $sink = new SpySink();
    $monitor = executionMonitor($sink);
    $first = new JobContext(
        'mail.send',
        1,
        'default',
        0,
        'corr-first',
        str_repeat('a', 32),
        'request-first',
    );
    expect($monitor->bootJob($first))->toBe($first->executionId);
    $monitor->external('mail', 'smtp.example.test', 1.0, 200);
    $monitor->executionCancelled();
    $monitor->finishExecution(130);

    $second = new JobContext('report.build', 1, 'default', 0);
    expect($monitor->bootJob($second))->toBe($second->executionId);
    $monitor->finishExecution(0);

    $row = $sink->batches[0]['executions'][0];
    expect($row['execution_id'])->toBe($first->executionId)
        ->and($row['correlation_id'])->toBe('corr-first')
        ->and($row['parent_execution_id'])->toBe($first->parentExecutionId)
        ->and($row['origin_request_id'])->toBe('request-first')
        ->and($row['name'])->toBe('mail.send')
        ->and($row['kind'])->toBe('job')
        ->and($row['outcome'])->toBe('cancelled')
        ->and($row['exit_code'])->toBeNull()
        ->and($sink->batches[0]['executionExternal'][0]['execution_id'])->toBe($first->executionId);

    $row = $sink->batches[1]['executions'][0];
    expect($row['execution_id'])->toBe($second->executionId)
        ->and($row['correlation_id'])->toBe($second->jobId)
        ->and($row['parent_execution_id'])->toBeNull()
        ->and($row['origin_request_id'])->toBeNull()
        ->and($row['outcome'])->toBe('success')
        ->and($sink->batches[1]['executionExternal'] ?? [])->toBe([])
        ->and($monitor->executionId())->toBeNull();
});

it('keeps job monitoring optional and rejects overlapping scopes', function (): void {
    $sink = new SpySink();
    $context = new JobContext('report.build', 1, 'default', 0);
    $monitor = executionMonitor($sink, ['jobs' => ['enabled' => false]]);
    expect($monitor->bootJob($context))->toBeNull();
    $monitor->finishExecution(0);
    expect($sink->calls)->toBe(0);

    $monitor = executionMonitor($sink);
    $monitor->bootExecution('command');
    expect(fn (): mixed => $monitor->bootJob($context))->toThrow(LogicException::class);
    $monitor->finishExecution(0);
    $monitor->bootJob($context);
    $monitor->finishExecution(null, new RuntimeException('job failed'));
    expect($sink->batches[1]['executions'][0]['outcome'])->toBe('failure')
        ->and($sink->batches[1]['executions'][0]['kind'])->toBe('job')
        ->and($sink->batches[1]['executionExceptions'][0]['execution_id'])->toBe($context->executionId);
});
