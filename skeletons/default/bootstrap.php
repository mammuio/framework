<?php

declare(strict_types=1);

use Mammu\Foundation\ConfigRepository;
use Mammu\Runtime\Application;

// In a standalone consumer project, require __DIR__ . '/vendor/autoload.php'.
$autoloadPath = is_file(__DIR__ . '/vendor/autoload.php')
    ? __DIR__ . '/vendor/autoload.php'
    : dirname(__DIR__, 2) . '/vendor/autoload.php';

require_once $autoloadPath;

$config = ConfigRepository::fromFile(__DIR__ . '/config.php');

return new Application($config);
