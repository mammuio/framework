<?php

declare(strict_types=1);

use Mammu\Support\Format;

it('parses dates between supported formats', function (): void {
    expect(Format::parseDate('2024-02-15', 'd/m/Y'))->toBe('15/02/2024')
        ->and(Format::parseDate('15/02/2024', 'Y-m-d'))->toBe('2024-02-15')
        ->and(Format::parseDate('2024-02-15', 'unsupported'))->toBeFalse()
        ->and(Format::parseDate('not-a-date', 'd/m/Y'))->toBeFalse();
});

it('formats phone numbers and Brazilian documents', function (): void {
    expect(Format::phone('(11) 98765-4321'))->toBe('(11) 98765-4321')
        ->and(Format::phone('08001234567'))->toBe('0800 123 4567')
        ->and(Format::phone(null))->toBeNull()
        ->and(Format::document('52998224725'))->toBe('529.982.247-25')
        ->and(Format::document('11222333000181'))->toBe('11.222.333/0001-81')
        ->and(Format::document('123'))->toBe('123')
        ->and(Format::document(null))->toBeNull();
});

it('formats CEP, ITF14 barcodes and card numbers', function (): void {
    expect(Format::cep('01310100'))->toBe('01310-100')
        ->and(Format::cep(null))->toBeNull()
        ->and(Format::cardNumber('1234567890123456'))->toBe('1234 5678 9012 3456')
        ->and(Format::itf14('12345678901234567890123456789012345678901234'))
        ->toContain('.')
        ->toContain(' ');
});
