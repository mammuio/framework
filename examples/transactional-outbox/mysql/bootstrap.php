<?php

declare(strict_types=1);

namespace Mammu\Examples\TransactionalOutbox\Mysql;

use Mammu\Enum\DbDriver;
use Mammu\Examples\TransactionalOutbox\Workflow;
use Mammu\Queue\Connection;
use Mammu\Queue\Registry;
use RuntimeException;
use Symfony\Component\Cache\Adapter\FilesystemAdapter;
use Symfony\Component\Cache\Psr16Cache;

require_once __DIR__ . '/../../../vendor/autoload.php';
require_once __DIR__ . '/../RecordProcessed.php';
require_once __DIR__ . '/../Workflow.php';

$database = getenv('MAMMU_PROOF_DATABASE');
$cacheDirectory = getenv('MAMMU_PROOF_CACHE');
if (!is_string($database) || preg_match('/\Amammu_proof_[a-f0-9]{16}\z/', $database) !== 1
    || !is_string($cacheDirectory) || !is_dir($cacheDirectory)) {
    throw new RuntimeException('Run this bootstrap only through prove.php.');
}
$db = [
    'driver' => DbDriver::MySQL,
    'host' => '127.0.0.1',
    'port' => 33384,
    'database' => $database,
    'username' => 'root',
    'password' => '',
];
$queue = ['enabled' => true, 'driver' => 'mysql', 'backoffSeconds' => 1];
$cache = new class (new FilesystemAdapter('proof', 30, $cacheDirectory), $cacheDirectory) extends Psr16Cache {
    public function __construct(FilesystemAdapter $pool, private readonly string $directory) {
        parent::__construct($pool);
    }

    public function delete($key): bool {
        $marker = $this->directory . '/fail-invalidation';
        if (is_file($marker) && unlink($marker)) {
            return false;
        }

        return parent::delete($key);
    }
};

return [
    'db' => ['default' => $db],
    'settings' => ['queue' => $queue + [
        'registry' => static function () use ($db, $cache): Registry {
            $jobs = new Registry();
            Workflow::register($jobs, Connection::open($db), $cache);

            return $jobs;
        },
    ]],
];
