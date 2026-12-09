<?php

declare(strict_types=1);

namespace Tests\Integration;

use LogicException;
use Mammu\Examples\TransactionalOutbox\Workflow;
use Mammu\Queue\JobContext;
use Mammu\Queue\Outbox;
use Mammu\Queue\Registry;
use PDO;
use RuntimeException;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Psr16Cache;

require_once __DIR__ . '/../../examples/transactional-outbox/RecordProcessed.php';
require_once __DIR__ . '/../../examples/transactional-outbox/Workflow.php';

function exampleDatabase(): PDO {
    $pdo = new PDO('sqlite::memory:', options: [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $pdo->exec('CREATE TABLE example_records (id INTEGER PRIMARY KEY, processed_count INTEGER NOT NULL DEFAULT 0)');
    $pdo->exec('CREATE TABLE example_receipts (job_id CHAR(32) PRIMARY KEY, record_id INTEGER NOT NULL)');
    $pdo->exec('INSERT INTO example_records VALUES (1,0)');

    return $pdo;
}

it('replays a job across consumer instances without repeating its committed domain effect', function (): void {
    $pdo = exampleDatabase();
    $pool = new ArrayAdapter();
    $reader = new Psr16Cache($pool);
    $reader->set('record.1', 0, 30);
    $context = new JobContext('record.process', 1, 'default', 0, correlationId: 'example-flow');

    foreach ([1, 2] as $attempt) {
        $jobs = new Registry();
        Workflow::register($jobs, $pdo, new Psr16Cache($pool));
        $job = $jobs->get('record.process', 1);
        $job->validate(['recordId' => 1]);
        $job->handle(['recordId' => 1], new JobContext(
            'record.process',
            1,
            'default',
            0,
            correlationId: $context->correlationId,
            jobId: $context->jobId,
            attempt: $attempt,
        ));
        expect($reader->has('record.1'))->toBeFalse();
        $reader->set('record.1', 1, 30);
    }

    expect((int) $pdo->query('SELECT processed_count FROM example_records')->fetchColumn())->toBe(1)
        ->and((int) $pdo->query('SELECT COUNT(*) FROM example_receipts')->fetchColumn())->toBe(1);
});

it('retries invalidation after a failure following domain commit', function (): void {
    $pdo = exampleDatabase();
    $cache = new class (new ArrayAdapter()) extends Psr16Cache {
        public bool $fail = true;

        public function delete($key): bool {
            if ($this->fail) {
                return false;
            }

            return parent::delete($key);
        }
    };
    $cache->set('record.1', 0, 30);
    $jobs = new Registry();
    Workflow::register($jobs, $pdo, $cache);
    $job = $jobs->get('record.process', 1);
    $context = new JobContext('record.process', 1, 'default', 0);

    expect(fn () => $job->handle(['recordId' => 1], $context))->toThrow(RuntimeException::class, 'invalidation failed');
    expect($cache->get('record.1'))->toBe(0)
        ->and((int) $pdo->query('SELECT processed_count FROM example_records')->fetchColumn())->toBe(1);

    $cache->fail = false;
    $job->handle(['recordId' => 1], $context);
    expect($cache->has('record.1'))->toBeFalse()
        ->and((int) $pdo->query('SELECT processed_count FROM example_records')->fetchColumn())->toBe(1);
});

it('rolls back the receipt when the domain effect fails so a retry can apply it', function (): void {
    $pdo = exampleDatabase();
    $jobs = new Registry();
    Workflow::register($jobs, $pdo, new Psr16Cache(new ArrayAdapter()));
    $job = $jobs->get('record.process', 1);
    $context = new JobContext('record.process', 1, 'default', 0);

    expect(fn () => $job->handle(['recordId' => 2], $context))->toThrow(RuntimeException::class, 'Record not found');
    expect($pdo->inTransaction())->toBeFalse()
        ->and((int) $pdo->query('SELECT COUNT(*) FROM example_receipts')->fetchColumn())->toBe(0);

    $pdo->exec('INSERT INTO example_records VALUES (2,0)');
    $job->handle(['recordId' => 2], $context);
    expect((int) $pdo->query('SELECT processed_count FROM example_records WHERE id=2')->fetchColumn())->toBe(1);
});

it('requires a transaction for the producer before performing any domain write', function (): void {
    $pdo = exampleDatabase();
    expect(fn () => Workflow::create($pdo, new Outbox(new Registry()), 2, 'example-flow'))
        ->toThrow(LogicException::class);
    expect((int) $pdo->query('SELECT COUNT(*) FROM example_records')->fetchColumn())->toBe(1);
});
