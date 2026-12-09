<?php

declare(strict_types=1);

it('keeps the legacy psf prefix out of every framework table, index and migration', function (): void {
    $root = dirname(__DIR__, 2) . '/packages/framework/src';
    $offenders = [];

    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
    foreach ($files as $file) {
        $content = $file->isFile() ? (string) file_get_contents($file->getPathname()) : '';

        if (
            str_contains($file->getFilename(), 'psf_')
            || str_contains($content, 'psf_')
            || preg_match('/\bPsf[A-Z]/', $content) === 1
        ) {
            $offenders[] = substr($file->getPathname(), strlen($root) + 1);
        }
    }

    expect($offenders)->toBe([]);
});
