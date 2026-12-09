<?php

declare(strict_types=1);

namespace Tests\Unit\Scheduler;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use LogicException;
use Mammu\Queue\Job;
use Mammu\Queue\Registry as JobRegistry;
use Mammu\Scheduler\Config;
use Mammu\Scheduler\Override;
use Mammu\Scheduler\Registry;
use Mammu\Scheduler\Schedule;
use Mammu\Scheduler\Scheduler;
use Mammu\Scheduler\Task;

it('computes interval and once schedules with whole-second precision', function (): void {
    $anchor = new DateTimeImmutable('2026-12-07T00:00:00Z');
    $interval = Schedule::every(60, $anchor);

    expect($interval->next($anchor)?->format(DATE_ATOM))->toBe('2026-12-07T00:01:00+00:00')
        ->and($interval->previous(new DateTimeImmutable('2026-12-07T00:02:30Z'))?->format(DATE_ATOM))
        ->toBe('2026-12-07T00:02:00+00:00');

    $once = Schedule::once($anchor);
    expect($once->next(new DateTimeImmutable('2026-12-06T23:59:59Z'))?->format(DATE_ATOM))
        ->toBe('2026-12-07T00:00:00+00:00')
        ->and($once->next($anchor))->toBeNull();

    expect(fn () => Schedule::once(new DateTimeImmutable('2026-12-07T00:00:00.123456Z')))
        ->toThrow(InvalidArgumentException::class);
});

it('detects dependency cycles in Scheduler Registry and evaluates Overrides', function (): void {
    $registry = new Registry();
    $anchor = new DateTimeImmutable('2026-12-07T00:00:00Z');

    $t1 = new Task('task.a', 1, Schedule::every(60, $anchor), 'job.a', dependencies: ['task.b']);
    $t2 = new Task('task.b', 1, Schedule::every(60, $anchor), 'job.b', dependencies: ['task.a']);
    $registry->register($t1);
    $registry->register($t2);

    expect(fn () => $registry->all())->toThrow(LogicException::class);

    $override = new Override(enabled: true, paused: true, resumeAt: new DateTimeImmutable('2026-12-07T01:00:00Z'));
    expect($override->active($t1, new DateTimeImmutable('2026-12-07T00:30:00Z')))->toBeFalse()
        ->and($override->active($t1, new DateTimeImmutable('2026-12-07T01:00:00Z')))->toBeTrue();
});

it('describes and plans tasks deterministically with injected clock', function (): void {
    $anchor = new DateTimeImmutable('2026-12-07T00:00:00Z');
    $now = new DateTimeImmutable('2026-12-07T00:02:00Z');

    $registry = new Registry();
    $registry->register(new Task('cleanup', 1, Schedule::every(60, $anchor), 'cleanup.run', ['days' => 7]));

    $jobs = new JobRegistry();
    $jobs->register(new Job('cleanup.run', 1, static fn (): bool => true, static fn (): null => null));

    $scheduler = new Scheduler(
        static fn (): DateTimeImmutable => $now,
        [
            'enabled' => true,
            'scope' => 'default',
            'lookbackSeconds' => 120,
            'registry' => static fn (): Registry => $registry,
        ],
        ['enabled' => true, 'driver' => 'mysql'],
        $jobs,
    );

    $described = $scheduler->describe();
    expect($described)->toHaveCount(1)
        ->and($described[0]['id'])->toBe('cleanup')
        ->and($described[0]['active'])->toBeTrue();

    $planned = $scheduler->plan(
        new DateTimeImmutable('2026-12-07T00:00:00Z', new DateTimeZone('UTC')),
        $now,
    );
    expect($planned)->toHaveCount(1);

    expect(fn () => Config::fromArray(['enabled' => false], true))->toThrow(LogicException::class);
});
