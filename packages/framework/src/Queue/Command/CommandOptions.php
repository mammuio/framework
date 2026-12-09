<?php

declare(strict_types=1);

namespace Mammu\Queue\Command;

use InvalidArgumentException;
use RuntimeException;
use Symfony\Component\Console\Input\InputInterface;

final class CommandOptions {
    public static function required(InputInterface $input, string $name): string {
        $value = $input->getOption($name);
        if (!is_string($value) || trim($value) === '') {
            throw new InvalidArgumentException('Required option: --' . $name);
        }
        return $value;
    }

    public static function number(InputInterface $input, string $name, int $min, int $max): int {
        $value = self::required($input, $name);
        if (!ctype_digit($value) || strlen($value) > 7 || (int) $value < $min || (int) $value > $max) {
            throw new InvalidArgumentException('Invalid limit: --' . $name);
        }
        return (int) $value;
    }

    /** @return array<string, mixed> */
    public static function document(InputInterface $input, string $name): array {
        $path = self::required($input, $name);
        self::localPath($path);
        if (!is_file($path)) {
            throw new InvalidArgumentException('Document must be a regular file.');
        }
        $file = @fopen($path, 'rb');
        if ($file === false) {
            throw new InvalidArgumentException('Document is unreadable.');
        }
        try {
            $stat = fstat($file);
            if ($stat === false || ($stat['mode'] & 0170000) !== 0100000 || $stat['size'] > 33554432) {
                throw new InvalidArgumentException('Document must be a regular file of at most 32 MiB.');
            }
            $bytes = stream_get_contents($file, 33554433);
            if ($bytes === false || strlen($bytes) > 33554432) {
                throw new RuntimeException('Document is unreadable or too large.');
            }
        } finally {
            fclose($file);
        }
        if (!str_starts_with(ltrim($bytes), '{')) {
            throw new InvalidArgumentException('Document must be a JSON object.');
        }
        $value = json_decode($bytes, true, 64, JSON_THROW_ON_ERROR);
        if (!is_array($value)) {
            throw new InvalidArgumentException('Document must be a JSON object.');
        }
        return $value;
    }

    public static function output(string $path): void {
        self::localPath($path);
        if (file_exists($path) || is_link($path) || !is_dir(dirname($path)) || !is_writable(dirname($path))) {
            throw new InvalidArgumentException('Output requires a new file in a writable directory.');
        }
    }

    private static function localPath(string $path): void {
        if ($path === '' || str_contains($path, "\0") || str_contains($path, '://')) {
            throw new InvalidArgumentException('A local file path is required.');
        }
    }
}
