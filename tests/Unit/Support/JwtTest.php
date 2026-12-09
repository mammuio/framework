<?php

declare(strict_types=1);

use Mammu\Foundation\ConfigRepository;
use Mammu\Support\Jwt;

it('encodes, verifies, and rejects expired or tampered JWT tokens', function (): void {
    $jwt = new Jwt('super_secret_signing_key_12345');
    $token = $jwt->encode(['sub' => 99, 'exp' => time() + 60]);

    $verified = $jwt->verify($token);
    expect($verified)->toBeArray()
        ->and($verified['sub'])->toBe(99);

    expect($jwt->verify($token . 'tamper'))->toBeFalse();

    $expired = $jwt->encode(['sub' => 99, 'exp' => time() - 10]);
    expect($jwt->verify($expired))->toBeFalse()
        ->and($jwt->decode($expired, false)['sub'])->toBe(99);
});

it('builds Jwt from ConfigRepository and enforces minimum secret length', function (): void {
    $config = ConfigRepository::fromArray([
        'jwt' => ['secret' => 'another_valid_secret_key', 'requireExp' => false],
    ]);

    $jwt = Jwt::fromConfig($config);
    $token = $jwt->encode(['sub' => 1]);
    expect($jwt->verify($token)['sub'])->toBe(1);

    expect(static fn (): Jwt => new Jwt('short'))
        ->toThrow(RuntimeException::class);
});
