<?php

use Phinx\Migration\AbstractMigration;

final class MammuQueueOutboxIdentity extends AbstractMigration {
    public function up(): void {
        $this->execute('CREATE TABLE IF NOT EXISTS mammu_queue_outbox_identity (
            singleton TINYINT PRIMARY KEY, identity JSON NULL, frozen TINYINT NOT NULL DEFAULT 0
        ) ENGINE=InnoDB');
        $this->execute('INSERT IGNORE INTO mammu_queue_outbox_identity VALUES (1,NULL,0)');
    }

    public function down(): void {
        throw new RuntimeException('Identidade da origem não pode ser removida automaticamente');
    }
}
