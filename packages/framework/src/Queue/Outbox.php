<?php

declare(strict_types=1);

namespace Mammu\Queue;

use InvalidArgumentException;
use LogicException;
use PDO;
use PDOException;
use RuntimeException;

/**
 * Explicit write on the domain PDO. Never commits, runs DDL, or publishes.
 */
final class Outbox {
    /**
     * @param array<string, mixed> $config
     * @param array<string, mixed> $dbConfigs
     */
    public function __construct(
        private readonly Registry $registry,
        private readonly array $config = ['enabled' => true, 'driver' => 'mysql'],
        private readonly array $dbConfigs = [],
    ) {
    }

    /**
     * @param array<string, mixed> $payload
     */
    public function append(
        PDO $source,
        string $name,
        array $payload,
        int $version = 1,
        string $queue = 'default',
        int $priority = 0,
        int $delaySeconds = 0,
        ?string $correlationId = null,
        ?string $parentExecutionId = null,
        ?string $originRequestId = null,
    ): OutboxEntry {
        $config = Config::fromArray($this->config);
        if ($config['driver'] === 'sync') {
            throw new LogicException('Outbox requires mysql or redis driver.');
        }
        if (!$source->inTransaction()) {
            throw new LogicException('Outbox requires an active transaction on the same PDO as the domain write.');
        }

        Connection::check($source);
        Config::queueName($queue);
        if ($priority < -32768 || $priority > 32767 || $delaySeconds < 0 || $delaySeconds > 31536000) {
            throw new InvalidArgumentException('Invalid priority or delay.');
        }

        /** @var int $maxBytes */
        $maxBytes = $config['maxPayloadBytes'];
        $payload = Payload::copy($payload, $maxBytes);
        $context = new JobContext($name, $version, $queue, $priority, $correlationId, $parentExecutionId, $originRequestId);
        $this->registry->get($name, $version)->validate($payload);

        // Lock held until domain commit/rollback; freeze drains in-flight appends.
        try {
            $stmt = $source->query('SELECT identity,frozen FROM mammu_queue_outbox_identity WHERE singleton=1 FOR SHARE');
        } catch (PDOException $error) {
            if ($error->getCode() !== '42S02') {
                throw $error;
            }
            throw new RuntimeException('Outbox identity schema missing; run queue:outbox:install.', 0, $error);
        }

        if ($stmt === false) {
            throw new RuntimeException('Outbox identity schema missing; run queue:outbox:install.');
        }

        try {
            $binding = $stmt->fetch(PDO::FETCH_ASSOC);
        } finally {
            $stmt->closeCursor();
        }

        if (!is_array($binding)) {
            throw new RuntimeException('Outbox identity schema missing; run queue:outbox:install.');
        }

        $identity = $binding['identity'] === null
            ? null
            : json_decode((string) $binding['identity'], true, 64, JSON_THROW_ON_ERROR);

        if (is_array($identity)) {
            if ($binding['frozen']) {
                throw new LogicException('Origin frozen; new generation requires explicit review.');
            }
            OutboxControl::configured($config, $this->dbConfigs)->assertWriter($identity);
        } elseif (OutboxControl::isConfigured($config)) {
            throw new LogicException('Configured authority requires binding the origin before append.');
        }

        $envelope = [
            'id' => $context->jobId,
            'name' => $name,
            'version' => $version,
            'queue' => $queue,
            'priority' => $priority,
            'payload' => $payload,
            'delaySeconds' => $delaySeconds,
            'correlationId' => $context->correlationId,
            'parentExecutionId' => $parentExecutionId,
            'originRequestId' => $originRequestId,
            'maxAttempts' => $config['maxAttempts'],
            'timeoutSeconds' => $config['timeoutSeconds'],
        ];
        if (is_array($identity)) {
            $envelope['outboxIdentity'] = $identity;
        }

        $stmt = $source->prepare('INSERT INTO mammu_queue_outbox (id,envelope,created_at) VALUES (?,?,UTC_TIMESTAMP(6))');
        try {
            $stmt->execute([
                $context->jobId,
                json_encode($envelope, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION),
            ]);
        } finally {
            $stmt->closeCursor();
        }

        // Local write receipt; durable only after caller commit.
        return new OutboxEntry($context->jobId, $context->correlationId);
    }
}
