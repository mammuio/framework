<?php

declare(strict_types=1);

use Mammu\Monitor\Notification\Throttle;

beforeEach(function (): void {
    $this->throttleDir = sys_get_temp_dir() . '/mammu-throttle-test-' . bin2hex(random_bytes(6));
    mkdir($this->throttleDir, 0777, true);
});

afterEach(function (): void {
    if (is_dir($this->throttleDir)) {
        foreach (glob($this->throttleDir . '/*') ?: [] as $file) {
            @unlink($file);
        }

        @rmdir($this->throttleDir);
    }
});

it('releases immediately without creating state when seconds is zero or negative', function (): void {
    $throttle = new Throttle(static fn (): int => 1000, $this->throttleDir);

    expect($throttle->acquire('alert|fp1', 0))->toBe(0);
    expect($throttle->acquire('alert|fp1', -5))->toBe(0);
    expect(glob($this->throttleDir . '/*'))->toBe([]);
});

it('suppresses repeated acquires within the window and reports suppressed count after expiry', function (): void {
    $now = 1000;
    $throttle = new Throttle(static function () use (&$now): int {
        return $now;
    }, $this->throttleDir);

    // First acquire opens a 60s window (until 1060).
    expect($throttle->acquire('slack|err1', 60))->toBe(0);

    // Within window: suppressed and counted.
    $now = 1010;
    expect($throttle->acquire('slack|err1', 60))->toBeNull();
    $now = 1059;
    expect($throttle->acquire('slack|err1', 60))->toBeNull();

    // At boundary (until == now): window expired, returns 2 suppressed and opens new window.
    $now = 1060;
    expect($throttle->acquire('slack|err1', 60))->toBe(2);

    // Next window starts fresh.
    $now = 1120;
    expect($throttle->acquire('slack|err1', 60))->toBe(0);
});

it('tracks different keys independently', function (): void {
    $now = 1000;
    $throttle = new Throttle(static fn (): int => $now, $this->throttleDir);

    expect($throttle->acquire('slack|fp1', 60))->toBe(0);
    expect($throttle->acquire('slack|fp1', 60))->toBeNull();
    expect($throttle->acquire('slack|fp2', 60))->toBe(0);
    expect($throttle->acquire('teams|fp1', 60))->toBe(0);
});

it('fails open when state directory is not writable', function (): void {
    $throttle = new Throttle(static fn (): int => 1000, $this->throttleDir . '/missing/nested');

    expect($throttle->acquire('slack|fp1', 60))->toBe(0);
});
