<?php

declare(strict_types=1);

namespace Mammu\Queue;

/**
 * Receipt verification/removal consumed by the certifier and compactor.
 */
interface OutboxReceiptStore {
    /**
     * @return array<string, mixed>|null
     */
    public function outboxBinding(): ?array;

    public function outboxLocation(): string;

    /**
     * @param array<string, mixed> $binding
     */
    public function bindOutbox(array $binding): void;

    /**
     * @param array<string, mixed> $identity
     * @param list<array<string, mixed>> $entries
     */
    public function verifyOutboxReceipts(array $identity, array $entries): void;

    /**
     * @param array<string, mixed> $identity
     * @param list<array<string, mixed>> $entries
     */
    public function compactOutboxReceipts(string $operationId, array $identity, array $entries): void;
}
