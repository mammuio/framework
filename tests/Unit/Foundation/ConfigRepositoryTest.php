<?php

declare(strict_types=1);

use Mammu\Foundation\ConfigRepository;
use Mammu\Foundation\LegacyPsfBridge;

afterEach(function (): void {
    LegacyPsfBridge::reset();
});

it('reads nested values by dot path and segment array', function (): void {
    $config = ConfigRepository::fromArray([
        'environment' => 'prd',
        'settings' => [
            'debug' => false,
            'cache' => [
                'enabled' => true,
            ],
        ],
    ]);

    expect($config->get('environment'))->toBe('prd')
        ->and($config->get('settings.cache.enabled'))->toBeTrue()
        ->and($config->get('settings.missing', 'fallback'))->toBe('fallback')
        ->and($config->getSegments(['settings', 'debug']))->toBeFalse()
        ->and($config->has('settings.cache.enabled'))->toBeTrue()
        ->and($config->has('settings.cache.ttl'))->toBeFalse();
});

it('loads configuration from a PHP file and rejects missing or invalid files', function (): void {
    $tmpFile = sys_get_temp_dir() . '/project_x_config_' . uniqid('', true) . '.php';
    file_put_contents($tmpFile, "<?php\nreturn ['app_name' => 'Demo'];\n");

    try {
        $config = ConfigRepository::fromFile($tmpFile);
        expect($config->get('app_name'))->toBe('Demo')
            ->and($config->normalized()['appName'])->toBe('Demo');
    } finally {
        @unlink($tmpFile);
    }

    expect(fn (): ConfigRepository => ConfigRepository::fromFile('/non-existent-config.php'))
        ->toThrow(RuntimeException::class);
});

it('delegates legacy bridge calls to bound config repository', function (): void {
    expect(LegacyPsfBridge::config('settings', 'debug'))->toBeFalse();

    $config = ConfigRepository::fromArray([
        'settings' => ['debug' => true],
    ]);
    LegacyPsfBridge::bind($config);

    expect(LegacyPsfBridge::config('settings', 'debug'))->toBeTrue()
        ->and(LegacyPsfBridge::config('settings', 'unknown'))->toBeFalse()
        ->and(LegacyPsfBridge::getConfig()->settings['debug'])->toBeTrue();
});
