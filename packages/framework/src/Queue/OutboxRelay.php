<?php

declare(strict_types=1);

namespace Mammu\Queue;

use InvalidArgumentException;
use LogicException;
use PDO;
use Throwable;

/**
 * One lock per publication; crash releases the lock and keeps the origin pending.
 */
final class OutboxRelay {
    /**
     * @param array<string, mixed> $config
     */
    public function __construct(
        private readonly PDO $source,
        private readonly Store $target,
        private readonly array $config = ['enabled' => true, 'driver' => 'mysql'],
    ) {
        if (Config::fromArray($this->config)['driver'] === 'sync') {
            throw new LogicException('Relay requires mysql or redis.');
        }
        Connection::check($source);
    }

    public function run(int $limit = 100): int {
        $config = Config::fromArray($this->config);
        if ($config['driver'] === 'sync') {
            throw new LogicException('Relay requires mysql or redis.');
        }
        if ($limit < 1 || $limit > 10000) {
            throw new InvalidArgumentException('Invalid relay limit.');
        }
        if ($this->source->inTransaction()) {
            throw new LogicException('Relay requires a dedicated PDO without an active external transaction.');
        }

        $count = 0;
        while ($count < $limit) {
            $this->source->beginTransaction();
            try {
                $stmt = $this->source->query(
                    'SELECT id,envelope FROM mammu_queue_outbox WHERE delivered_at IS NULL ORDER BY created_at,id LIMIT 1 FOR UPDATE SKIP LOCKED',
                );
                if ($stmt === false) {
                    $this->source->commit();
                    break;
                }
                try {
                    $row = $stmt->fetch(PDO::FETCH_ASSOC);
                } finally {
                    $stmt->closeCursor();
                }

                if (!is_array($row)) {
                    $this->source->commit();
                    break;
                }

                /** @var array<string, mixed> $envelope */
                $envelope = json_decode((string) $row['envelope'], true, 64, JSON_THROW_ON_ERROR);
                $this->target->publishOutbox($envelope);

                $update = $this->source->prepare('UPDATE mammu_queue_outbox SET delivered_at=UTC_TIMESTAMP(6) WHERE id=?');
                try {
                    $update->execute([$row['id']]);
                } finally {
                    $update->closeCursor();
                }

                $this->source->commit();
                $count++;
            } catch (Throwable $e) {
                // @phpstan-ignore if.alwaysFalse
                if ($this->source->inTransaction()) {
                    $this->source->rollBack();
                }
                throw $e;
            }
        }

        return $count;
    }

    /**
     * Delivered entries only; target receipts are preserved indefinitely.
     */
    public function prune(int $days, int $limit = 1000): int {
        Config::fromArray($this->config);
        if ($this->source->inTransaction()) {
            throw new LogicException('Prune requires a dedicated PDO.');
        }
        if ($days < 1 || $days > 36500 || $limit < 1 || $limit > 10000) {
            throw new InvalidArgumentException('Invalid retention.');
        }

        $stmt = $this->source->prepare("DELETE FROM mammu_queue_outbox WHERE delivered_at<UTC_TIMESTAMP(6)-INTERVAL ? DAY LIMIT {$limit}");
        try {
            $stmt->execute([$days]);

            return $stmt->rowCount();
        } finally {
            $stmt->closeCursor();
        }
    }
}
