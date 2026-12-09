<?php

declare(strict_types=1);

namespace Mammu\Database;

use Symfony\Component\Console\Application;

/**
 * Helper for the `bin/phinx` wrapper (consumer project root and default Phinx config).
 */
final class PhinxCli {
    /** @var list<string> */
    private const PHINX_CONFIG_FILES = ['phinx.php', 'phinx.json', 'phinx.yaml', 'phinx.yml'];

    public static function projectRoot(?string $fallback = null): string {
        $envRoot = getenv('MAMMU_PROJECT_ROOT');

        return self::resolveProjectRoot(
            is_string($envRoot) ? $envRoot : null,
            $fallback ?? (string) getcwd(),
        );
    }

    public static function resolveProjectRoot(?string $projectRoot, string $fallback): string {
        if ($projectRoot !== null && $projectRoot !== '') {
            return rtrim($projectRoot, '/\\');
        }

        return rtrim($fallback, '/\\');
    }

    /**
     * Returns the framework `phinx.php` path unless the current working directory
     * already has its own Phinx configuration file.
     */
    public static function defaultConfigFile(string $cwd, string $frameworkConfig): ?string {
        $normalizedCwd = rtrim($cwd, '/\\');
        foreach (self::PHINX_CONFIG_FILES as $file) {
            if (is_file($normalizedCwd . DIRECTORY_SEPARATOR . $file)) {
                return null;
            }
        }

        return $frameworkConfig;
    }

    public static function applyDefaultConfig(Application $app, string $configFile): void {
        $definition = $app->getDefinition();
        if ($definition->hasOption('configuration')) {
            $definition->getOption('configuration')->setDefault($configFile);
        }
    }
}
