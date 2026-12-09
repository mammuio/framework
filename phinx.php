<?php

declare(strict_types=1);

use Mammu\Console\Bootstrap;
use Mammu\Database\PhinxCli;
use Mammu\Database\PhinxEnvironments;

$projectRoot = PhinxCli::projectRoot(dirname(__FILE__));
$configFile = getenv('MAMMU_CONFIG');
$repository = Bootstrap::configuration($projectRoot, is_string($configFile) ? $configFile : null);

$dbConfigs = $repository->get('db', []);
if (!is_array($dbConfigs) || $dbConfigs === []) {
    throw new RuntimeException('Database configurations not found or invalid. Ensure config/framework.php or MAMMU_CONFIG defines "db".');
}

/** @var array<string, array<string, mixed>> $dbConfigs */
$environments = PhinxEnvironments::fromDbConfigs($dbConfigs);
if ($environments === []) {
    throw new RuntimeException('No valid database environment configuration found.');
}

$defaultEnvironment = (string) array_key_first($environments);

return [
    'paths' => [
        'migrations' => $projectRoot . '/db/migrations',
        'seeds' => $projectRoot . '/db/seeds',
    ],
    'environments' => [
        'default_migration_table' => 'phinxlog',
        'default_environment' => $defaultEnvironment,
    ] + $environments,
];
