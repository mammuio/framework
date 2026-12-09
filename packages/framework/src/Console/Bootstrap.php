<?php

declare(strict_types=1);

namespace Mammu\Console;

use Mammu\Foundation\ConfigRepository;
use RuntimeException;

/** Loads an explicitly selected configuration file; performs no runtime boot. */
final class Bootstrap {
    public static function configuration(string $projectRoot, ?string $configFile = null): ConfigRepository {
        if ($configFile === null || $configFile === '') {
            foreach (['config/framework.php', 'config.php'] as $candidate) {
                $path = rtrim($projectRoot, '/\\') . '/' . $candidate;
                if (is_file($path)) {
                    return ConfigRepository::fromFile($path);
                }
            }
            // Local diagnostics and command help work before application setup.
            return new ConfigRepository();
        }
        if (!str_starts_with($configFile, '/')) {
            $configFile = rtrim($projectRoot, '/\\') . '/' . $configFile;
        }
        if (!is_file($configFile)) {
            throw new RuntimeException('Console configuration file not found.');
        }
        return ConfigRepository::fromFile($configFile);
    }
}
