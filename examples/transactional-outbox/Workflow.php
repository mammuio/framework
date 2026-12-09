<?php

declare(strict_types=1);

namespace Mammu\Examples\TransactionalOutbox;

use LogicException;
use Mammu\Events\Context;
use Mammu\Events\Definition;
use Mammu\Events\Dispatcher;
use Mammu\Events\Listener;
use Mammu\Events\Registry as EventRegistry;
use Mammu\Queue\Job;
use Mammu\Queue\JobContext;
use Mammu\Queue\Outbox;
use Mammu\Queue\OutboxEntry;
use Mammu\Queue\Registry;
use PDO;
use Psr\SimpleCache\CacheInterface;
use RuntimeException;
use Throwable;

/** Application-owned example; PDO and caches are injected per worker/job. */
final class Workflow {
    public static function register(Registry $jobs, PDO $domain, CacheInterface $cache): void {
        $events = new EventRegistry();
        $events->register(new Definition(
            'record.processed',
            1,
            RecordProcessed::class,
            static fn (RecordProcessed $event): array => ['recordId' => $event->recordId],
            static fn (array $data): RecordProcessed => new RecordProcessed($data['recordId']),
            static fn (array $data): bool => count($data) === 1
                && is_int($data['recordId'] ?? null) && $data['recordId'] > 0,
        ));
        $events->listen(new Listener(
            'record.invalidate',
            'record.processed',
            1,
            static function (RecordProcessed $event) use ($cache): void {
                if (!$cache->delete('record.' . $event->recordId)) {
                    throw new RuntimeException('Record cache invalidation failed.');
                }
            },
        ));
        $dispatcher = new Dispatcher($events, $jobs);
        $jobs->register(new Job(
            'record.process',
            1,
            static fn (array $payload): bool => count($payload) === 1
                && is_int($payload['recordId'] ?? null) && $payload['recordId'] > 0,
            static function (array $payload, JobContext $job) use ($domain, $dispatcher): void {
                self::apply($domain, $payload['recordId'], $job->jobId);
                // Repeat on replay: a previous attempt may have committed before invalidation failed.
                $dispatcher->dispatchAfterCommit($domain, new RecordProcessed($payload['recordId']), new Context(
                    eventId: $job->jobId,
                    correlationId: $job->correlationId,
                    parentExecutionId: $job->executionId,
                    originRequestId: $job->originRequestId,
                    job: $job,
                ));
            },
        ));
    }

    /** Caller owns commit/rollback; domain write and outbox append use exactly the same PDO. */
    public static function create(PDO $domain, Outbox $outbox, int $recordId, string $correlationId): OutboxEntry {
        if (!$domain->inTransaction()) {
            throw new LogicException('Begin the domain transaction before creating a record.');
        }
        $statement = $domain->prepare('INSERT INTO example_records (id,processed_count) VALUES (?,0)');
        $statement->execute([$recordId]);

        return $outbox->append($domain, 'record.process', ['recordId' => $recordId], correlationId: $correlationId);
    }

    private static function apply(PDO $domain, int $recordId, string $jobId): void {
        self::beginConsumerTransaction($domain);
        try {
            $receipt = $domain->prepare('SELECT record_id FROM example_receipts WHERE job_id=?');
            $receipt->execute([$jobId]);
            $existing = $receipt->fetchColumn();
            $receipt->closeCursor();
            if ($existing === false) {
                // A concurrent duplicate can fail this unique insert. Roll back and let Queue retry.
                $insert = $domain->prepare('INSERT INTO example_receipts (job_id,record_id) VALUES (?,?)');
                $insert->execute([$jobId, $recordId]);
                $update = $domain->prepare('UPDATE example_records SET processed_count=processed_count+1 WHERE id=?');
                $update->execute([$recordId]);
                if ($update->rowCount() !== 1) {
                    throw new RuntimeException('Record not found.');
                }
            } elseif ((int) $existing !== $recordId) {
                throw new LogicException('Job identity reused with a different record.');
            }
            $domain->commit();
        } catch (Throwable $error) {
            if ($domain->inTransaction()) {
                $domain->rollBack();
            }
            throw $error;
        }
    }

    private static function beginConsumerTransaction(PDO $domain): void {
        if ($domain->inTransaction()) {
            throw new LogicException('Consumer requires a dedicated PDO outside a transaction.');
        }
        $domain->beginTransaction();
    }

}
