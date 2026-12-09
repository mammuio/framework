<?php

declare(strict_types=1);

namespace Mammu\Ai;

use Closure;
use InvalidArgumentException;
use RuntimeException;

/**
 * Local store for large model files that are too big to version: a manifest maps a logical name to a pinned HTTPS URL
 * and a SHA-256, and `fetch()` downloads atomically (temporary file, checksum, rename). A file that fails the checksum
 * is never left in place, so a half-downloaded or tampered model cannot be loaded.
 */
final class ModelStore {
    private const NAME_PATTERN = '/\A[A-Za-z0-9][A-Za-z0-9._-]{0,127}\z/';

    /** @var array<string, array{url: string, sha256: string, file: string}> */
    private array $models = [];

    /** @var Closure(string, string): void */
    private Closure $downloader;

    /**
     * @param array<string, array{url: string, sha256: string, file?: string}> $models logical name => entry
     * @param (callable(string, string): void)|null $downloader receives the URL and the destination path
     */
    public function __construct(
        private readonly string $directory,
        array $models,
        ?callable $downloader = null,
    ) {
        foreach ($models as $name => $entry) {
            $file = $entry['file'] ?? $name;
            if (
                preg_match(self::NAME_PATTERN, (string) $name) !== 1
                || preg_match(self::NAME_PATTERN, $file) !== 1
                || !str_starts_with($entry['url'], 'https://')
                || preg_match('/\A[a-f0-9]{64}\z/', $entry['sha256']) !== 1
            ) {
                throw new InvalidArgumentException('Invalid model manifest entry: ' . $name);
            }
            $this->models[(string) $name] = ['url' => $entry['url'], 'sha256' => $entry['sha256'], 'file' => $file];
        }
        $this->downloader = Closure::fromCallable($downloader ?? self::download(...));
    }

    /**
     * @return list<string>
     */
    public function names(): array {
        return array_map('strval', array_keys($this->models));
    }

    public function has(string $name): bool {
        return isset($this->models[$name]);
    }

    public function path(string $name): string {
        return rtrim($this->directory, '/') . '/' . $this->entry($name)['file'];
    }

    /** Cheap check (file exists, not empty); `verify()` recomputes the checksum. */
    public function isAvailable(string $name): bool {
        $path = $this->path($name);

        return is_file($path) && filesize($path) > 0;
    }

    public function verify(string $name): bool {
        return $this->isAvailable($name)
            && hash_equals($this->entry($name)['sha256'], (string) hash_file('sha256', $this->path($name)));
    }

    /**
     * @return bool true when a download happened, false when a verified file was already there
     */
    public function fetch(string $name, bool $force = false): bool {
        $entry = $this->entry($name);
        if (!$force && $this->verify($name)) {
            return false;
        }

        $directory = rtrim($this->directory, '/');
        if (!is_dir($directory) && !@mkdir($directory, 0775, true) && !is_dir($directory)) {
            throw new RuntimeException('Cannot create model directory: ' . $directory);
        }

        $temporary = $directory . '/.' . $entry['file'] . '.' . bin2hex(random_bytes(6)) . '.part';
        try {
            ($this->downloader)($entry['url'], $temporary);
            $actual = is_file($temporary) ? (string) hash_file('sha256', $temporary) : '';
            if (!hash_equals($entry['sha256'], $actual)) {
                throw new RuntimeException('Checksum mismatch for model ' . $name . '.');
            }
            if (!rename($temporary, $this->path($name))) {
                throw new RuntimeException('Cannot move model into place: ' . $name);
            }
        } finally {
            if (is_file($temporary)) {
                @unlink($temporary);
            }
        }

        return true;
    }

    /**
     * @return array<string, array{path: string, available: bool, size: int|null, sha256: string}>
     */
    public function status(): array {
        $status = [];
        foreach ($this->models as $name => $entry) {
            $available = $this->isAvailable((string) $name);
            $status[(string) $name] = [
                'path' => $this->path((string) $name),
                'available' => $available,
                'size' => $available ? (int) filesize($this->path((string) $name)) : null,
                'sha256' => $entry['sha256'],
            ];
        }

        return $status;
    }

    /**
     * @return array{url: string, sha256: string, file: string}
     */
    private function entry(string $name): array {
        return $this->models[$name] ?? throw new InvalidArgumentException('Unknown model: ' . $name);
    }

    private static function download(string $url, string $destination): void {
        $handle = fopen($destination, 'wb');
        if ($handle === false) {
            throw new RuntimeException('Cannot write ' . $destination);
        }
        $curl = curl_init($url);
        if ($curl === false) {
            fclose($handle);
            throw new RuntimeException('Cannot start download.');
        }
        curl_setopt_array($curl, [
            CURLOPT_FILE => $handle,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 3,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_CONNECTTIMEOUT => 15,
            CURLOPT_TIMEOUT => 1800,
            CURLOPT_FAILONERROR => true,
        ]);
        $ok = curl_exec($curl);
        $error = curl_error($curl);
        fclose($handle);
        if ($ok !== true) {
            throw new RuntimeException('Model download failed: ' . $error);
        }
    }
}
