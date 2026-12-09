<?php

declare(strict_types=1);

use Mammu\Support\Valid;

it('validates CPF and CNPJ documents', function (): void {
    expect(Valid::cpf('529.982.247-25'))->toBeTrue()
        ->and(Valid::cpf('52998224725'))->toBeTrue()
        ->and(Valid::cpf('123.456.789-00'))->toBeFalse()
        ->and(Valid::cpf(''))->toBeFalse()
        ->and(Valid::cpf(null))->toBeFalse()
        ->and(Valid::cnpj('11.222.333/0001-81'))->toBeTrue()
        ->and(Valid::cnpj('11222333000181'))->toBeTrue()
        ->and(Valid::cnpj('11.222.333/0001-82'))->toBeFalse()
        ->and(Valid::cnpj(null))->toBeFalse();
});

it('validates e-mail addresses and dates', function (): void {
    expect(Valid::email('user@example.com'))->toBe('user@example.com')
        ->and(Valid::email('invalid'))->toBeFalse()
        ->and(Valid::email(''))->toBeFalse()
        ->and(Valid::date('2024-02-15'))->toBeTrue()
        ->and(Valid::date('2024/02/15'))->toBeTrue()
        ->and(Valid::date('not-a-date'))->toBeFalse()
        ->and(Valid::date(''))->toBeFalse();
});

it('validates pix random keys and booleans', function (): void {
    expect(Valid::pixRandomKey('123e4567-e89b-42d3-a456-426614174000'))->toBeTrue()
        ->and(Valid::pixRandomKey('123e4567-e89b-12d3-a456-426614174000'))->toBeFalse()
        ->and(Valid::pixRandomKey('not-a-key'))->toBeFalse()
        ->and(Valid::boolean('true'))->toBeTrue()
        ->and(Valid::boolean('1'))->toBeTrue()
        ->and(Valid::boolean('on'))->toBeTrue()
        ->and(Valid::boolean('false'))->toBeFalse()
        ->and(Valid::boolean('0'))->toBeFalse()
        ->and(Valid::boolean('off'))->toBeFalse()
        ->and(Valid::boolean('maybe'))->toBeFalse();
});
