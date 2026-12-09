<?php

declare(strict_types=1);

use Mammu\Support\Miscellaneous;

it('calculates age intervals', function (): void {
    $age = Miscellaneous::calculateAge('2000-06-15', new DateTimeImmutable('2024-06-15'));

    expect($age->y)->toBe(24)
        ->and($age->m)->toBe(0)
        ->and(Miscellaneous::calculeAge('2000-06-15')->y)->toBeGreaterThanOrEqual(25);
});

it('finds the next business day ignoring weekends and holidays', function (): void {
    expect(Miscellaneous::nextBusinessDay('2024-01-05'))->toBe('2024-01-08')
        ->and(Miscellaneous::nextBusinessDay('2024-01-04'))->toBe('2024-01-05')
        ->and(Miscellaneous::nextBusinessDay('2024-01-05', ['2024-01-08' => 'Holiday']))->toBe('2024-01-09')
        ->and(Miscellaneous::nextDayUtil('2024-01-05'))->toBe('2024-01-08');
});

it('resolves month names and pix key types', function (): void {
    expect(Miscellaneous::monthName(2))->toBe('fevereiro')
        ->and(Miscellaneous::monthName('02'))->toBe('fevereiro')
        ->and(Miscellaneous::monthName(12))->toBe('dezembro')
        ->and(Miscellaneous::monthName(13))->toBe('')
        ->and(Miscellaneous::pixKeyType('user@example.com'))->toBe('email')
        ->and(Miscellaneous::pixKeyType('529.982.247-25'))->toBe('cpf')
        ->and(Miscellaneous::pixKeyType('11.222.333/0001-81'))->toBe('cnpj')
        ->and(Miscellaneous::pixKeyType('123e4567-e89b-42d3-a456-426614174000'))->toBe('randomic')
        ->and(Miscellaneous::pixKeyType('not-a-key'))->toBeFalse()
        ->and(Miscellaneous::pixKeyType(null))->toBeFalse();
});
