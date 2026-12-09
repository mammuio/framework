#!/usr/bin/env php
<?php

declare(strict_types=1);

namespace Mammu\Release;

use ZipArchive;

$archivePath = $argv[1] ?? '';
if ($archivePath === '' || !is_file($archivePath)) {
    fwrite(STDERR, "Usage: php .github/scripts/verify-archive.php /path/to/package.zip\n");
    exit(1);
}

$requiredFiles = [
    'LICENSE',
    'README.md',
    'composer.json',
    'phinx.php',
    'bin/framework',
    'bin/phinx',
    'packages/framework/src/Runtime/Application.php',
    'packages/framework/src/Ai/HttpClient.php',
    'packages/framework/src/Realtime/RealtimeManager.php',
    'packages/framework/src/Operations/OperationsService.php',
    'skeletons/default/composer.json',
];

$forbiddenPatterns = [
    '#(?:^|/)\.old(?:/|$)#',
    '#(?:^|/)\.project(?:/|$)#',
    '#(?:^|/)\.github(?:/|$)#',
    '#(?:^|/)\.vscode(?:/|$)#',
    '#(?:^|/)apps(?:/|$)#',
    '#(?:^|/)Mammu-Brand-Kit(?:/|$)#',
    '#(?:^|/)tests(?:/|$)#',
    '#(?:^|/)vendor(?:/|$)#',
    '#(?:^|/)\.env(?:\..*)?$#',
    '#\.log$#i',
];

$zip = new ZipArchive();
if ($zip->open($archivePath) !== true) {
    fwrite(STDERR, "Cannot open package archive.\n");
    exit(1);
}

$files = [];
$errors = [];
for ($index = 0; $index < $zip->numFiles; $index++) {
    $name = $zip->getNameIndex($index);
    if ($name === false) {
        $errors[] = 'Cannot read an archive entry name.';
        continue;
    }
    $files[$name] = true;
    foreach ($forbiddenPatterns as $pattern) {
        if (preg_match($pattern, $name) === 1) {
            $errors[] = 'Forbidden archive entry: ' . $name;
        }
    }
}

$migrationFound = false;
foreach (array_keys($files) as $name) {
    if (preg_match('#^packages/framework/src/(?:Cache|Monitor|Queue|Scheduler)/migrations/.+\.php$#', $name) === 1) {
        $migrationFound = true;
        break;
    }
}
if (!$migrationFound) {
    $errors[] = 'No module migration was found in the archive.';
}

foreach ($requiredFiles as $requiredFile) {
    if (!isset($files[$requiredFile])) {
        $errors[] = 'Required archive entry is missing: ' . $requiredFile;
    }
}
$zip->close();

if ($errors !== []) {
    fwrite(STDERR, implode("\n", array_unique($errors)) . "\n");
    exit(1);
}

echo 'Archive verified: ' . count($files) . " entries; required files present and forbidden files absent.\n";
