<?php

declare(strict_types=1);

namespace Mammu\Events;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Mammu\Queue\Observer as QueueObserver;
use PDO;
use PDOException;

/**
 * Read-only view of event delivery, built on facts the framework already records instead of a second ledger:
 * every asynchronous listener is a queue job named `events.<listener>`, so its runs, failures, wait and run time
 * come from the queue attempt ledger, and one `correlationId` ties an event to everything it caused.
 *
 * Synchronous listeners run inside the dispatching request or job and appear in that execution's Monitor record;
 * they have no delivery of their own.
 */
final class Observer {
    private readonly QueueObserver $queue;

    public function __construct(
        private readonly PDO $pdo,
        private readonly Registry $registry,
    ) {
        $this->queue = new QueueObserver($pdo);
    }

    /**
     * Every registered event with its listeners; async listeners carry the last window of delivery numbers.
     *
     * @return list<array<string, mixed>>
     */
    public function catalog(DateTimeInterface $from, DateTimeInterface $to): array {
        $events = $this->registry->describe();
        $names = $this->asyncJobs($events);
        $stats = array_column($this->queue->stats($from, $to, 200, $names), null, 'name');
        $backlog = $this->backlog($names);

        foreach ($events as &$event) {
            foreach ($event['listeners'] as &$listener) {
                $listener['delivery'] = $listener['async']
                    ? ($stats[$listener['job']] ?? ['runs' => 0]) + ['pending' => $backlog[$listener['job']] ?? 0]
                    : null;
            }

            unset($listener);
        }

        unset($event);

        return $events;
    }

    /**
     * Newest listener deliveries first.
     *
     * @return list<array<string, mixed>>
     */
    public function deliveries(?string $state = null, ?string $listenerJob = null, int $limit = 50): array {
        $names = $this->asyncJobs($this->registry->describe());

        if ($listenerJob !== null && $listenerJob !== '') {
            $names = in_array($listenerJob, $names, true) ? [$listenerJob] : [];
        }

        return $this->queue->jobs(state: $state, limit: $limit, names: $names);
    }

    /**
     * Everything one correlation id caused: the listener jobs and any other job it published, oldest first.
     *
     * @return list<array<string, mixed>>
     */
    public function trace(string $correlationId): array {
        if (preg_match('/\A[A-Za-z0-9_-]{1,64}\z/', $correlationId) !== 1) {
            return [];
        }

        $jobs = $this->queue->jobs(limit: 200, correlationId: $correlationId);

        return array_reverse($jobs);
    }

    /**
     * Transactional outbox state on the origin database: events that were committed but not yet handed to the queue.
     * `installed` is false when the outbox table does not exist there.
     *
     * @return array<string, mixed>
     */
    public function outbox(): array {
        try {
            $statement = $this->pdo->query(
                'SELECT SUM(delivered_at IS NULL) AS pending,
                    MIN(CASE WHEN delivered_at IS NULL THEN created_at END) AS oldestPendingAt,
                    MAX(delivered_at) AS lastDeliveredAt,
                    SUM(delivered_at >= UTC_TIMESTAMP(6) - INTERVAL 1 HOUR) AS deliveredLastHour
                FROM mammu_queue_outbox',
            );
            $row = $statement === false ? [] : ($statement->fetch(PDO::FETCH_ASSOC) ?: []);
        } catch (PDOException $e) {
            if ($e->getCode() === '42S02') {
                return ['installed' => false];
            }

            throw $e;
        }

        $oldest = $row['oldestPendingAt'] ?? null;

        return [
            'installed' => true,
            'pending' => (int) ($row['pending'] ?? 0),
            'oldestPendingAt' => $oldest,
            'oldestPendingSeconds' => $oldest === null
                ? 0
                : max(0, (new DateTimeImmutable('now', new DateTimeZone('UTC')))->getTimestamp()
                    - (new DateTimeImmutable($oldest, new DateTimeZone('UTC')))->getTimestamp()),
            'lastDeliveredAt' => $row['lastDeliveredAt'] ?? null,
            'deliveredLastHour' => (int) ($row['deliveredLastHour'] ?? 0),
        ];
    }

    /**
     * @param list<array<string, mixed>> $events
     * @return list<string>
     */
    private function asyncJobs(array $events): array {
        $names = [];

        foreach ($events as $event) {
            foreach ($event['listeners'] as $listener) {
                if ($listener['async']) {
                    $names[] = (string) $listener['job'];
                }
            }
        }

        return array_values(array_unique($names));
    }

    /**
     * Pending jobs per listener job name.
     *
     * @param list<string> $names
     * @return array<string, int>
     */
    private function backlog(array $names): array {
        if ($names === []) {
            return [];
        }

        $statement = $this->pdo->prepare(
            "SELECT name, COUNT(*) AS total FROM mammu_queue_jobs WHERE state = 'pending' AND name IN ("
            . implode(',', array_fill(0, count($names), '?')) . ') GROUP BY name',
        );
        $statement->execute($names);

        return array_map('intval', $statement->fetchAll(PDO::FETCH_KEY_PAIR));
    }
}
