<?php

use Phinx\Migration\AbstractMigration;

final class MammuQueueOutbox extends AbstractMigration {
    public function up(): void {
        $this->execute('CREATE TABLE IF NOT EXISTS mammu_queue_outbox (
            id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
            envelope JSON NOT NULL, created_at DATETIME(6) NOT NULL,
            delivered_at DATETIME(6) NULL,
            KEY idx_outbox_pending (delivered_at,created_at,id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin');
    }

    public function down(): void {
        throw new RuntimeException('Outbox não pode ser removida automaticamente');
    }
}
