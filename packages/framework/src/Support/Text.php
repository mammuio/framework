<?php

declare(strict_types=1);

namespace Mammu\Support;

/**
 * Text normalization and presentation helpers.
 */
final class Text {
    /** @var list<string> */
    private const NAME_PREPOSITIONS = ['de', 'da', 'di', 'do', 'dos', 'du'];

    public static function capitalizeName(string $name): string {
        $parts = explode(' ', $name);
        $result = '';

        foreach ($parts as $part) {
            $normalized = strtolower($part);
            if (!in_array($normalized, self::NAME_PREPOSITIONS, true)) {
                $normalized = ucfirst($normalized);
            }

            $result .= $normalized . ' ';
        }

        return trim($result);
    }

    public static function reduceName(string $name, int $size = 20, bool $removePrepositions = true): string {
        if (strlen($name) <= ($size - 2)) {
            return $name;
        }

        $name = strip_tags($name);
        $parts = preg_split('/\s+/', trim($name));
        if ($parts === false || count($parts) <= 1) {
            return $name;
        }

        $firstName = $parts[0];
        $surnameIndex = count($parts) - 1;
        $surname = trim($parts[$surnameIndex]);
        $middle = '';

        for ($index = 1; $index < $surnameIndex; $index++) {
            if (in_array($parts[$index], self::NAME_PREPOSITIONS, true)) {
                continue;
            }

            if (strlen($firstName . ' ' . $middle . ' ' . $surname) <= $size) {
                $middle .= ' ' . strtoupper(substr($parts[$index], 0, 1)) . '.';
            }
        }

        return trim($firstName . $middle . ' ' . $surname);
    }

    public static function limit(string $text, int $limit): string {
        if (strlen($text) < $limit) {
            return $text;
        }

        $position = strrpos(substr($text, 0, $limit), ' ');
        $cut = $position === false ? substr($text, 0, $limit) : substr($text, 0, $position);

        return $cut . '...';
    }

    public static function slugify(string $string): string {
        /** @var array<string, string> $map */
        $map = [
            'Š' => 'S', 'š' => 's', 'Đ' => 'Dj', 'đ' => 'dj', 'Ž' => 'Z', 'ž' => 'z',
            'Č' => 'C', 'č' => 'c', 'Ć' => 'C', 'ć' => 'c', 'À' => 'A', 'Á' => 'A',
            'Â' => 'A', 'Ã' => 'A', 'Ä' => 'A', 'Å' => 'A', 'Æ' => 'A', 'Ç' => 'C',
            'È' => 'E', 'É' => 'E', 'Ê' => 'E', 'Ë' => 'E', 'Ì' => 'I', 'Í' => 'I',
            'Î' => 'I', 'Ï' => 'I', 'Ñ' => 'N', 'Ò' => 'O', 'Ó' => 'O', 'Ô' => 'O',
            'Õ' => 'O', 'Ö' => 'O', 'Ø' => 'O', 'Ù' => 'U', 'Ú' => 'U', 'Û' => 'U',
            'Ü' => 'U', 'Ý' => 'Y', 'Þ' => 'B', 'ß' => 'Ss', 'à' => 'a', 'á' => 'a',
            'â' => 'a', 'ã' => 'a', 'ä' => 'a', 'å' => 'a', 'æ' => 'a', 'ç' => 'c',
            'è' => 'e', 'é' => 'e', 'ê' => 'e', 'ë' => 'e', 'ì' => 'i', 'í' => 'i',
            'î' => 'i', 'ï' => 'i', 'ð' => 'o', 'ñ' => 'n', 'ò' => 'o', 'ó' => 'o',
            'ô' => 'o', 'õ' => 'o', 'ö' => 'o', 'ø' => 'o', 'ù' => 'u', 'ú' => 'u',
            'û' => 'u', 'ý' => 'y', 'þ' => 'b', '&' => 'e', 'ÿ' => 'y', 'Ŕ' => 'R',
            'ŕ' => 'r', '/' => '-', ' ' => '-', '.' => '-',
        ];

        $string = strtr($string, $map);
        $string = (string) preg_replace('/\(|\)/', '', $string);
        $string = (string) preg_replace('/[\t\n]/', ' ', $string);
        $string = (string) preg_replace('/\s{2,}/', ' ', $string);
        $string = (string) preg_replace('/[^[:alnum:]]/', '-', $string);
        $string = (string) preg_replace('/-{2,}/', '-', $string);

        return strtolower($string);
    }

    public static function accentClear(string $string): string {
        /** @var array<string, string> $map */
        $map = [
            'á' => 'a', 'à' => 'a', 'ã' => 'a', 'â' => 'a', 'ä' => 'a', 'å' => 'a',
            'é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e',
            'í' => 'i', 'ì' => 'i', 'î' => 'i', 'ï' => 'i',
            'ó' => 'o', 'ò' => 'o', 'õ' => 'o', 'ô' => 'o', 'ö' => 'o', 'ø' => 'o',
            'ú' => 'u', 'ù' => 'u', 'û' => 'u', 'ü' => 'u',
            'ç' => 'c',
            'Á' => 'A', 'À' => 'A', 'Ã' => 'A', 'Â' => 'A', 'Ä' => 'A', 'Å' => 'A',
            'É' => 'E', 'È' => 'E', 'Ê' => 'E', 'Ë' => 'E',
            'Í' => 'I', 'Ì' => 'I', 'Î' => 'I', 'Ï' => 'I',
            'Ó' => 'O', 'Ò' => 'O', 'Õ' => 'O', 'Ô' => 'O', 'Ö' => 'O', 'Ø' => 'O',
            'Ú' => 'U', 'Ù' => 'U', 'Û' => 'U', 'Ü' => 'U',
            'Ç' => 'C',
        ];

        return strtr($string, $map);
    }
}
