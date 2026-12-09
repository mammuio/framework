<?php

use Phinx\Migration\AbstractMigration;

final class MammuQueueOutboxReceipts extends AbstractMigration {
    public function up(): void {
        $this->execute('CREATE TABLE IF NOT EXISTS mammu_queue_outbox_receipts (
            id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
            fingerprint CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            correlation_id VARCHAR(64) NOT NULL, created_at DATETIME(6) NOT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin');
    }

    public function down(): void {
        throw new RuntimeException('Recibos outbox não podem ser removidos automaticamente');
    }
}
