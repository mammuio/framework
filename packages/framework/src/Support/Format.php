<?php

declare(strict_types=1);

namespace Mammu\Support;

use DateTime;

/**
 * Presentation formatters for dates, documents, phone numbers and cards.
 */
final class Format {
    /** @var list<string> */
    private const DATE_FORMATS = [
        'd/m/Y', 'd/m/Y H', 'd/m/Y H:i', 'd/m/Y H:i:s',
        'Y-m-d', 'Y-m', 'm-d', 'Y-m-d H', 'Y-m-d H:i', 'Y-m-d H:i:s',
        'H:i:s', 'H:i',
    ];

    public static function parseDate(string $date, string $outputFormat = 'd/m/Y'): string|false {
        if (!in_array($outputFormat, self::DATE_FORMATS, true)) {
            return false;
        }

        foreach (self::DATE_FORMATS as $format) {
            $parsed = DateTime::createFromFormat($format, $date);
            if ($parsed !== false) {
                return $parsed->format($outputFormat);
            }
        }

        return false;
    }

    public static function phone(?string $number = null): string|false|null {
        if (empty($number)) {
            return null;
        }

        $digits = preg_replace('/[^0-9]/', '', $number);
        if (!is_string($digits) || $digits === '') {
            return false;
        }

        $firstDigits = substr($digits, 0, 4);
        $specials = ['0300', '0500', '0800', '0900', '3003', '4003', '4004'];
        $size = strlen($digits);

        if (in_array($firstDigits, $specials, true)) {
            if ($size === 11) {
                return substr($digits, 0, 4) . ' ' . substr($digits, 4, 3) . ' ' . substr($digits, -4);
            }

            if ($size === 8) {
                return substr($digits, 0, 4) . ' ' . substr($digits, -4);
            }

            return false;
        }

        $formatted = substr($digits, 2, $size === 11 ? 5 : 4) . '-' . substr($digits, -4);
        if ($size > 8) {
            $formatted = '(' . substr($digits, 0, 2) . ') ' . $formatted;
        }

        return $formatted;
    }

    public static function document(?string $number): ?string {
        if (empty($number)) {
            return null;
        }

        $digits = preg_replace('/[^0-9]/', '', $number);
        if (!is_string($digits)) {
            return null;
        }

        if (strlen($digits) === 11) {
            return (string) preg_replace('/(\d{3})(\d{3})(\d{3})(\d{2})/', '$1.$2.$3-$4', $digits);
        }

        if (strlen($digits) === 14) {
            return (string) preg_replace('/(\d{2})(\d{3})(\d{3})(\d{4})(\d{2})/', '$1.$2.$3/$4-$5', $digits);
        }

        return $digits;
    }

    public static function cep(?string $number): ?string {
        if (empty($number)) {
            return null;
        }

        $digits = preg_replace('/[^0-9]/', '', $number);
        if (!is_string($digits)) {
            return null;
        }

        $matches = [];
        if (preg_match('/([0-9]{1,2})([0-9]{3})([0-9]{3})?$/', $digits, $matches) === 1) {
            return $matches[1] . $matches[2] . '-' . ($matches[3] ?? '');
        }

        return $digits;
    }

    public static function itf14(string $code): string {
        return substr($code, 0, 5) . '.'
            . substr($code, 5, 5) . ' '
            . substr($code, 10, 5) . '.'
            . substr($code, 15, 6) . ' '
            . substr($code, 21, 5) . '.'
            . substr($code, 26, 6) . ' '
            . substr($code, 32, 1) . ' '
            . substr($code, 33, 14);
    }

    public static function cardNumber(string|int $number): string {
        return trim(chunk_split((string) $number, 4, ' '));
    }
}
