<?php

declare(strict_types=1);

namespace Mammu\Monitor;

use Closure;
use Throwable;

/**
 * Monitor circuit breaker.
 *
 * Protects the application from a slow or unavailable monitoring database:
 * after N consecutive failures the breaker opens and stays open for the
 * cooldown. It uses APCu when available and active on the current SAPI;
 * otherwise a `mammu-monitor-<md5(key)>.json` file with `{failures, open_until}`.
 * It never throws: any I/O error is treated as "closed".
 */
final class CircuitBreaker {
    private Closure $clock;
    private string $dir;
    private string $id;

    /**
     * @param string        $key             identifies the protected resource (e.g. `db:<database>`)
     * @param int           $failures        consecutive failures before opening
     * @param int           $cooldownSeconds time open after opening
     * @param Closure|null $clock           clock in seconds (test seam; defaults to time())
     * @param string|null   $dir             flag file directory (defaults to sys_get_temp_dir())
     * @param bool|null     $apcu            forces APCu on/off (test seam; null auto-detects)
     */
    public function __construct(
        private string $key,
        private int $failures,
        private int $cooldownSeconds,
        ?Closure $clock = null,
        ?string $dir = null,
        private readonly ?bool $apcu = null,
    ) {
        $this->clock = $clock ?? static fn (): int => time();
        $this->dir = rtrim($dir ?? sys_get_temp_dir(), '/\\');
        $this->id = 'mammu-monitor-' . md5($key);
    }

    /** Whether the breaker is open right now. */
    public function isOpen(): bool {
        return $this->openUntil($this->load()) > $this->now();
    }

    /** Records a failure; returns true only on the call that opens the breaker. */
    public function recordFailure(): bool {
        $state = $this->load();
        if ($this->openUntil($state) > $this->now()) {
            return false;
        }
        $count = (int) ($state['failures'] ?? 0) + 1;
        if ($count >= $this->failures) {
            $this->save(['failures' => 0, 'open_until' => $this->now() + $this->cooldownSeconds]);
            return true;
        }
        $this->save(['failures' => $count, 'open_until' => 0]);
        return false;
    }

    /**
     * Records success: resets the failure counter and closes the breaker.
     * It only writes when there is something to reset (avoids I/O on every
     * stored request).
     */
    public function recordSuccess(): void {
        $state = $this->load();
        if ((int) ($state['failures'] ?? 0) === 0 && $this->openUntil($state) === 0) {
            return;
        }
        $this->save(['failures' => 0, 'open_until' => 0]);
    }

    /** Opens immediately; returns true if it was closed. */
    public function trip(): bool {
        $wasClosed = !$this->isOpen();
        $this->save(['failures' => 0, 'open_until' => $this->now() + $this->cooldownSeconds]);
        return $wasClosed;
    }

    private function now(): int {
        return (int) ($this->clock)();
    }

    /**
     * @param array<string, mixed> $state
     */
    private function openUntil(array $state): int {
        return (int) ($state['open_until'] ?? 0);
    }

    /** APCu available and active on the current SAPI. */
    private function useApcu(): bool {
        if ($this->apcu !== null) {
            return $this->apcu;
        }

        if (!function_exists('apcu_fetch') || !filter_var(ini_get('apc.enabled'), FILTER_VALIDATE_BOOLEAN)) {
            return false;
        }
        return PHP_SAPI !== 'cli' || filter_var(ini_get('apc.enable_cli'), FILTER_VALIDATE_BOOLEAN);
    }

    private function path(): string {
        return $this->dir . DIRECTORY_SEPARATOR . $this->id . '.json';
    }

    /**
     * @return array<string, mixed>
     */
    private function load(): array {
        try {
            if ($this->useApcu()) {
                $v = apcu_fetch($this->id, $ok);
                return $ok && is_array($v) ? $v : [];
            }
            $path = $this->path();
            $raw = is_file($path) ? file_get_contents($path) : false;
            $v = $raw === false ? null : json_decode($raw, true);
            return is_array($v) ? $v : [];
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * @param array<string, mixed> $state
     */
    private function save(array $state): void {
        try {
            if ($this->useApcu()) {
                apcu_store($this->id, $state);
                return;
            }
            @file_put_contents($this->path(), json_encode($state), LOCK_EX);
        } catch (Throwable) {
            // The breaker never throws.
        }
    }
}
