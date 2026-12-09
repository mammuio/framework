<?php

declare(strict_types=1);

use Mammu\Ai\ModelStore;

function modelStoreDir(): string {
    $dir = sys_get_temp_dir() . '/mammu-models-' . bin2hex(random_bytes(4));
    mkdir($dir);

    return $dir;
}

it('downloads, verifies and reuses a pinned model', function (): void {
    $dir = modelStoreDir();
    $calls = 0;
    $store = new ModelStore(
        $dir,
        ['tiny' => ['url' => 'https://example.test/tiny.onnx', 'sha256' => hash('sha256', 'abc'), 'file' => 'tiny.onnx']],
        static function (string $url, string $to) use (&$calls): void {
            $calls++;
            file_put_contents($to, 'abc');
        },
    );

    expect($store->isAvailable('tiny'))->toBeFalse()
        ->and($store->fetch('tiny'))->toBeTrue()
        ->and($store->fetch('tiny'))->toBeFalse()
        ->and($calls)->toBe(1)
        ->and($store->verify('tiny'))->toBeTrue()
        ->and($store->status()['tiny']['size'])->toBe(3)
        ->and(file_get_contents($dir . '/tiny.onnx'))->toBe('abc');
});

it('never leaves a file that fails the checksum', function (): void {
    $dir = modelStoreDir();
    $store = new ModelStore(
        $dir,
        ['bad' => ['url' => 'https://example.test/bad', 'sha256' => hash('sha256', 'good')]],
        static fn (string $url, string $to): bool|int => file_put_contents($to, 'tampered'),
    );

    expect(fn () => $store->fetch('bad'))->toThrow(RuntimeException::class, 'Checksum mismatch')
        ->and(glob($dir . '/*') ?: [])->toBe([])
        ->and(glob($dir . '/.*.part') ?: [])->toBe([]);
});

it('replaces a corrupted file on fetch and rejects unsafe manifests', function (): void {
    $dir = modelStoreDir();
    file_put_contents($dir . '/m', 'corrupt');
    $store = new ModelStore(
        $dir,
        ['m' => ['url' => 'https://example.test/m', 'sha256' => hash('sha256', 'ok')]],
        static fn (string $url, string $to): bool|int => file_put_contents($to, 'ok'),
    );

    expect($store->isAvailable('m'))->toBeTrue()
        ->and($store->verify('m'))->toBeFalse()
        ->and($store->fetch('m'))->toBeTrue()
        ->and($store->verify('m'))->toBeTrue()
        ->and(fn () => new ModelStore($dir, ['x' => ['url' => 'http://insecure', 'sha256' => str_repeat('a', 64)]]))->toThrow(InvalidArgumentException::class)
        ->and(fn () => new ModelStore($dir, ['../x' => ['url' => 'https://a', 'sha256' => str_repeat('a', 64)]]))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $store->path('nope'))->toThrow(InvalidArgumentException::class);
});
