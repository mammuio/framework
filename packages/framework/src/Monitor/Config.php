<?php

declare(strict_types=1);

namespace Mammu\Monitor;

use Mammu\Foundation\ConfigRepository;
use Mammu\Support\ConfigKeys;

/**
 * Immutable monitor configuration.
 *
 * Reads `settings.monitor`, applies global defaults with a recursive merge and
 * accepts legacy snake_case keys. Nested defaults survive scalar overrides so a
 * malformed section never disables unrelated settings.
 */
final class Config {
    private const DEFAULTS = [
        'enabled' => false,
        'jobs' => ['enabled' => false, 'storeExceptionMessage' => false],
        'executions' => ['enabled' => false, 'storeExceptionMessage' => false],
        'sample' => ['normal' => 0.1],
        'slowMs' => ['request' => 1000, 'query' => 200, 'external' => 1000, 'command' => 1000, 'job' => 1000],
        'maxEventsPerRequest' => 200,
        'retention' => ['rawDays' => 7, 'aggregateDays' => 90],
        'breaker' => ['failures' => 3, 'cooldownSeconds' => 300],
        'connectTimeout' => 1,
        'exposeRequestId' => true,
        'storeUser' => true,
        'userIdProperty' => 'id',
        'autoMigrate' => false,
        'storeExceptionMessage' => true,
        'api' => ['enabled' => false],
        // Glob patterns of matched route patterns that are never recorded (monitor and health polling).
        'ignoreRoutes' => [],
    ];

    /** @var array<string, mixed>|null */
    private ?array $resolved = null;

    /**
     * @param array<string, mixed> $settings Raw `settings.monitor` subtree.
     */
    public function __construct(
        private readonly array $settings = [],
    ) {
    }

    /**
     * @param array<string, mixed> $settings
     */
    public static function fromArray(array $settings): self {
        return new self($settings);
    }

    public static function fromRepository(ConfigRepository $config): self {
        $settings = $config->get('settings.monitor', []);

        return new self(is_array($settings) ? $settings : []);
    }

    public function enabled(): bool {
        return (bool) $this->get('enabled', false);
    }

    /**
     * Reads a dotted path. Legacy snake_case segments are accepted.
     */
    public function get(string $dotPath, mixed $default = null): mixed {
        $value = $this->all();

        foreach (explode('.', $dotPath) as $key) {
            $key = ConfigKeys::camelKey($key);

            if (!is_array($value) || !array_key_exists($key, $value)) {
                return $default;
            }

            $value = $value[$key];
        }

        return $value;
    }

    /**
     * Normal sampling rate clamped to [0, 1]. Invalid values fall back to 0.1.
     */
    public function sampleNormal(): float {
        $value = $this->get('sample.normal');

        if ((!is_int($value) && !is_float($value)) || $value < 0) {
            return 0.1;
        }

        return (float) min($value, 1.0);
    }

    /**
     * Connection key in `db` used by the monitor sink.
     */
    public function database(): string {
        $database = $this->get('database');

        return is_string($database) && $database !== '' ? $database : 'default';
    }

    /**
     * @return array<string, mixed>
     */
    private function all(): array {
        if ($this->resolved !== null) {
            return $this->resolved;
        }

        return $this->resolved = self::merge(
            self::DEFAULTS,
            ConfigKeys::camelize($this->settings, ['notifiers']),
        );
    }

    /**
     * @param array<string, mixed> $defaults
     * @param array<string, mixed> $override
     * @return array<string, mixed>
     */
    private static function merge(array $defaults, array $override): array {
        foreach ($override as $key => $value) {
            if (array_key_exists($key, $defaults) && is_array($defaults[$key])) {
                if (is_array($value)) {
                    $defaults[$key] = self::merge($defaults[$key], $value);
                }

                continue;
            }

            $defaults[$key] = $value;
        }

        return $defaults;
    }
}
