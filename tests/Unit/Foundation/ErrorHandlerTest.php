<?php

declare(strict_types=1);

use Mammu\Foundation\ErrorHandler;

it('hides internal details on 500 errors when debug is false and exposes them when true', function (): void {
    $logged = [];
    $prodHandler = new ErrorHandler(false, static function (Throwable $e) use (&$logged): void {
        $logged[] = $e->getMessage();
    });
    $devHandler = new ErrorHandler(true, static function (): void {
    });

    $exception = new RuntimeException('Database password invalid');

    $prodResult = $prodHandler->handle($exception);
    $devResult = $devHandler->handle($exception);

    expect($logged)->toBe(['Database password invalid'])
        ->and($prodResult['status'])->toBe(500)
        ->and($prodResult['payload'])->toBe(['message' => 'Internal server error'])
        ->and($devResult['status'])->toBe(500)
        ->and($devResult['payload']['message'])->toBe('Database password invalid')
        ->and($devResult['payload'])->toHaveKeys(['code', 'file', 'line']);
});

it('preserves 4xx status codes and client messages', function (): void {
    $handler = new ErrorHandler(false, static function (): void {
    });
    $result = $handler->handle(new InvalidArgumentException('Invalid email address', 422));

    expect($result['status'])->toBe(422)
        ->and($result['payload'])->toBe(['message' => 'Invalid email address']);
});
