<?php

declare(strict_types=1);

namespace Mammu\Support;

/**
 * Stateless validators for Brazilian and general-purpose formats.
 */
final class Valid {
    public static function cpf(mixed $number): bool {
        if (empty($number)) {
            return false;
        }

        $digits = preg_replace('/[^0-9]/', '', (string) $number);
        if (!is_string($digits)) {
            return false;
        }

        $digits = str_pad($digits, 11, '0', STR_PAD_LEFT);

        $invalid = [
            '00000000000', '11111111111', '22222222222', '33333333333', '44444444444',
            '55555555555', '66666666666', '77777777777', '88888888888', '99999999999',
        ];

        if (strlen($digits) !== 11 || in_array($digits, $invalid, true)) {
            return false;
        }

        for ($position = 9; $position < 11; $position++) {
            $sum = 0;
            for ($index = 0; $index < $position; $index++) {
                $sum += (int) $digits[$index] * (($position + 1) - $index);
            }

            $digit = ((10 * $sum) % 11) % 10;

            if ((int) $digits[$position] !== $digit) {
                return false;
            }
        }

        return true;
    }

    public static function cnpj(mixed $number): bool {
        if (empty($number)) {
            return false;
        }

        $digits = preg_replace('/[^0-9]/', '', (string) $number);
        if (!is_string($digits)) {
            return false;
        }

        $digits = str_pad($digits, 14, '0', STR_PAD_LEFT);

        $invalid = [
            '00000000000000', '11111111111111', '22222222222222', '33333333333333',
            '44444444444444', '55555555555555', '66666666666666', '77777777777777',
            '88888888888888', '99999999999999',
        ];

        if (strlen($digits) !== 14 || in_array($digits, $invalid, true)) {
            return false;
        }

        /** @var list<int> $split */
        $split = array_map(static fn (string $digit): int => (int) $digit, str_split($digits));

        $firstWeight = 5;
        $secondWeight = 6;
        $firstSum = 0;
        $secondSum = 0;

        for ($index = 0; $index < 13; $index++) {
            $firstWeight = $firstWeight === 1 ? 9 : $firstWeight;
            $secondWeight = $secondWeight === 1 ? 9 : $secondWeight;

            $secondSum += $split[$index] * $secondWeight;

            if ($index < 12) {
                $firstSum += $split[$index] * $firstWeight;
            }

            $firstWeight--;
            $secondWeight--;
        }

        $firstDigit = $firstSum % 11 < 2 ? 0 : 11 - $firstSum % 11;
        $secondDigit = $secondSum % 11 < 2 ? 0 : 11 - $secondSum % 11;

        return $split[12] === $firstDigit && $split[13] === $secondDigit;
    }

    public static function email(mixed $email): string|false {
        $result = filter_var(trim((string) $email), FILTER_VALIDATE_EMAIL);

        return is_string($result) ? $result : false;
    }

    public static function date(mixed $date): bool {
        $value = trim((string) $date);
        if ($value === '') {
            return false;
        }

        $timestamp = strtotime($value);
        if ($timestamp === false) {
            return false;
        }

        return checkdate(
            (int) date('m', $timestamp),
            (int) date('d', $timestamp),
            (int) date('Y', $timestamp),
        );
    }

    public static function pixRandomKey(mixed $key): bool {
        return preg_match(
            '/^[0-9A-F]{8}-[0-9A-F]{4}-4[0-9A-F]{3}-[89AB][0-9A-F]{3}-[0-9A-F]{12}$/i',
            (string) $key,
        ) === 1;
    }

    public static function boolean(mixed $value): bool {
        $result = filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);

        return $result ?? false;
    }
}
