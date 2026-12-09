<?php

declare(strict_types=1);

namespace Mammu\Module;

use Closure;
use InvalidArgumentException;

/** Explicit application-scoped descriptor; callbacks run only when requested. */
final class Module {
    /**
     * @param list<string> $capabilities
     * @param Closure(): bool $enabled
     * @param Closure(): string $diagnose
     * @param Closure(?string): void $install
     * @param array<string, string> $requires Composer package => a class it provides
     */
    public function __construct(
        public readonly string $name,
        public readonly array $capabilities,
        private readonly Closure $enabled,
        private readonly Closure $diagnose,
        private readonly Closure $install,
        private readonly array $requires = [],
    ) {
        if (preg_match('/\A[a-z][a-z0-9-]*\z/', $name) !== 1) {
            throw new InvalidArgumentException('Invalid module name.');
        }
    }

    /** @return array{name: string, enabled: bool, capabilities: list<string>, diagnostic: string} */
    public function describe(): array {
        return [
            'name' => $this->name,
            'enabled' => ($this->enabled)(),
            'capabilities' => $this->capabilities,
            'diagnostic' => ($this->diagnose)() . $this->missingSuffix(),
        ];
    }

    /**
     * Composer packages this module needs that are not installed. Checked by class presence, without autoloading side
     * effects beyond the class itself.
     *
     * @return list<string>
     */
    public function missingPackages(): array {
        $missing = [];
        foreach ($this->requires as $package => $class) {
            if (!class_exists($class) && !interface_exists($class)) {
                $missing[] = $package;
            }
        }

        return $missing;
    }

    private function missingSuffix(): string {
        $missing = $this->missingPackages();

        return $missing === [] ? '' : ' Missing packages: composer require ' . implode(' ', $missing) . '.';
    }

    public function install(?string $environment = null): void {
        ($this->install)($environment);
    }
}
