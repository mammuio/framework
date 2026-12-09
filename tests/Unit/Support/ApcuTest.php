<?php

declare(strict_types=1);

use Mammu\Support\Apcu;

it('reports availability according to the APCu extension and CLI flag', function (): void {
    $expected = extension_loaded('apcu')
        && function_exists('apcu_cache_info')
        && (PHP_SAPI !== 'cli' || filter_var(ini_get('apc.enable_cli'), FILTER_VALIDATE_BOOLEAN));

    expect(Apcu::isAvailable())->toBe((bool) $expected);
});

it('degrades gracefully when APCu is not available', function (): void {
    if (Apcu::isAvailable()) {
        expect(Apcu::getStorage())->toBeArray()
            ->and(Apcu::clear('__projectx_missing__'))->toBeInt();

        return;
    }

    expect(Apcu::getStorage())->toBeFalse()
        ->and(Apcu::clear('__projectx_missing__'))->toBeFalse()
        ->and(Apcu::clear())->toBeFalse();
});
