<?php

declare(strict_types=1);

namespace Mammu\Monitor\Notification;

use Closure;
use Throwable;

/**
 * Default throttle: APCu when active on the current SAPI (valid per
 * server/FPM pool); otherwise a file in `sys_get_temp_dir()` guarded by `flock`.
 *
 * The `psf-notify-` file prefix is kept for compatibility with existing
 * installations during the migration. Never throws.
 */
final class Throttle implements ThrottleInterface {
    private Closure $clock;
    private string $dir;

    /**
     * @param Closure(): int|null $clock clock in seconds (test seam; defaults to time())
     * @param string|null         $dir   state directory (defaults to sys_get_temp_dir())
     */
    public function __construct(?Closure $clock = null, ?string $dir = null) {
        $this->clock = $clock ?? static fn (): int => time();
        $this->dir = rtrim($dir ?? sys_get_temp_dir(), '/\\');
    }

    public function acquire(string $key, int $seconds): ?int {
        if ($seconds <= 0) {
            return 0;
        }

        try {
            $id = 'psf-notify-' . sha1($key);

            return $this->apcuEnabled() ? $this->viaApcu($id, $seconds) : $this->viaFile($id, $seconds);
        } catch (Throwable) {
            return 0;
        }
    }

    private function apcuEnabled(): bool {
        return function_exists('apcu_add')
            && filter_var(ini_get('apc.enabled'), FILTER_VALIDATE_BOOLEAN)
            && (PHP_SAPI !== 'cli' || filter_var(ini_get('apc.enable_cli'), FILTER_VALIDATE_BOOLEAN));
    }

    private function viaApcu(string $id, int $seconds): ?int {
        // apcu_add is atomic: only one request opens the window.
        if (apcu_add($id, 1, $seconds)) {
            $suppressed = (int) apcu_fetch($id . ':n');
            apcu_delete($id . ':n');

            return $suppressed;
        }

        // The counter lives a bit longer than the window so it can be read on the next send.
        apcu_inc($id . ':n', 1, $success, $seconds + 3600);

        return null;
    }

    private function viaFile(string $id, int $seconds): ?int {
        if (!is_dir($this->dir) || !is_writable($this->dir)) {
            return 0;
        }

        $handle = @fopen($this->dir . DIRECTORY_SEPARATOR . $id . '.json', 'c+');

        if ($handle === false) {
            return 0;
        }

        try {
            if (!flock($handle, LOCK_EX)) {
                return 0;
            }

            $now = ($this->clock)();
            $state = json_decode((string) stream_get_contents($handle), true);
            $state = is_array($state) ? $state : [];

            if ((int) ($state['until'] ?? 0) > $now) {
                $state['suppressed'] = (int) ($state['suppressed'] ?? 0) + 1;
                $this->write($handle, $state);

                return null;
            }

            $suppressed = (int) ($state['suppressed'] ?? 0);
            $this->write($handle, ['until' => $now + $seconds, 'suppressed' => 0]);

            return $suppressed;
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    /**
     * @param resource             $handle
     * @param array<string, mixed> $state
     */
    private function write($handle, array $state): void {
        ftruncate($handle, 0);
        rewind($handle);
        fwrite($handle, (string) json_encode($state));
    }
}
