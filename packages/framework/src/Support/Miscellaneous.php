<?php

declare(strict_types=1);

namespace Mammu\Support;

use DateInterval;
use DateTimeImmutable;
use DateTimeInterface;

/**
 * Miscellaneous date and domain helpers.
 */
final class Miscellaneous {
    /** @var array<int|string, string> */
    private const MONTHS = [
        '01' => 'Janeiro',
        '02' => 'Fevereiro',
        '03' => 'Março',
        '04' => 'Abril',
        '05' => 'Maio',
        '06' => 'Junho',
        '07' => 'Julho',
        '08' => 'Agosto',
        '09' => 'Setembro',
        '10' => 'Outubro',
        '11' => 'Novembro',
        '12' => 'Dezembro',
    ];

    /**
     * Calculates the interval between a date and the reference instant.
     */
    public static function calculateAge(string|DateTimeInterface $date, ?DateTimeInterface $now = null): DateInterval {
        $start = $date instanceof DateTimeInterface ? $date : new DateTimeImmutable($date);
        $reference = $now ?? new DateTimeImmutable();

        return $start->diff($reference);
    }

    /**
     * Returns the next business day (Monday-Friday) that is not in the given holiday map.
     *
     * @param array<string, mixed> $holidays Dates keyed by `Y-m-d`.
     */
    public static function nextBusinessDay(?string $date = null, array $holidays = []): ?string {
        $base = $date === null || $date === '' ? new DateTimeImmutable('today') : new DateTimeImmutable($date);

        for ($offset = 1; $offset < 15; $offset++) {
            $candidate = $base->modify(sprintf('+%d days', $offset));
            $weekDay = (int) $candidate->format('w');

            if ($weekDay === 0 || $weekDay === 6) {
                continue;
            }

            $formatted = $candidate->format('Y-m-d');
            if (array_key_exists($formatted, $holidays)) {
                continue;
            }

            return $formatted;
        }

        return null;
    }

    public static function monthName(int|string $number): string {
        $normalized = $number < 10 ? str_pad((string) $number, 2, '0', STR_PAD_LEFT) : (string) $number;

        return isset(self::MONTHS[$normalized]) ? mb_strtolower(self::MONTHS[$normalized]) : '';
    }

    public static function pixKeyType(?string $key): string|false {
        if ($key === null || $key === '') {
            return false;
        }

        if (Valid::email($key) !== false) {
            return 'email';
        }

        if (Valid::cpf($key)) {
            return 'cpf';
        }

        if (Valid::cnpj($key)) {
            return 'cnpj';
        }

        if (Valid::pixRandomKey($key)) {
            return 'randomic';
        }

        return false;
    }

    /**
     * @deprecated Use {@see self::calculateAge()} instead.
     */
    public static function calculeAge(string|DateTimeInterface $date): DateInterval {
        return self::calculateAge($date);
    }

    /**
     * @deprecated Use {@see self::nextBusinessDay()} instead.
     *
     * @param array<string, mixed> $holidays
     */
    public static function nextDayUtil(?string $date = null, array $holidays = []): ?string {
        return self::nextBusinessDay($date, $holidays);
    }
}
