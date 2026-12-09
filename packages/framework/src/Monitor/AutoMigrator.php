<?php

declare(strict_types=1);

namespace Mammu\Monitor;

use Throwable;

/** Request-scoped, opt-in migration attempt serialized by a local file lock. */
final class AutoMigrator {
    public const MIGRATED = 'migrated';
    public const LOCKED = 'locked';
    public const UNAVAILABLE = 'unavailable';
    public const REFUSED = 'refused';

    private ?string $lastError = null;

    public function __construct(
        private readonly Installer $installer,
        private readonly string $environment,
        private readonly ?string $lockDir = null,
    ) {
    }

    public function run(): string {
        $this->lastError = null;

        if (in_array(strtolower($this->environment), ['prd', 'prod', 'production'], true)) {
            return self::REFUSED;
        }

        try {
            $path = $this->lockPath();

            if (!is_dir(dirname($path))) {
                $this->lastError = 'Unable to open Monitor migration lock.';

                return self::UNAVAILABLE;
            }

            $handle = @fopen($path, 'c');

            if ($handle === false) {
                $this->lastError = 'Unable to open Monitor migration lock.';

                return self::UNAVAILABLE;
            }

            try {
                $wouldBlock = 0;

                if (!flock($handle, LOCK_EX | LOCK_NB, $wouldBlock)) {
                    if ($wouldBlock !== 0) {
                        return self::LOCKED;
                    }

                    $this->lastError = 'Unable to acquire Monitor migration lock.';

                    return self::UNAVAILABLE;
                }

                try {
                    if (!$this->installer->isInstalled()) {
                        $this->installer->install();
                    }

                    return self::MIGRATED;
                } finally {
                    flock($handle, LOCK_UN);
                }
            } finally {
                fclose($handle);
            }
        } catch (Throwable $exception) {
            // Driver messages can contain credentials; retain only the class.
            $this->lastError = 'Monitor migration failed: ' . $exception::class;

            return self::UNAVAILABLE;
        }
    }

    public function lastError(): ?string {
        return $this->lastError;
    }

    private function lockPath(): string {
        return rtrim($this->lockDir ?? sys_get_temp_dir(), '/\\')
            . '/mammu-monitor-' . md5($this->installer->database()) . '.lock';
    }
}
