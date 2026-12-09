<?php

use Phinx\Migration\AbstractMigration;

final class MammuQueueOutboxAuthority extends AbstractMigration {
    public function up(): void {
        $this->execute('CREATE TABLE IF NOT EXISTS mammu_queue_outbox_authority (
            singleton TINYINT PRIMARY KEY, authority_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL
        ) ENGINE=InnoDB');
        $this->execute("INSERT IGNORE INTO mammu_queue_outbox_authority VALUES (1, '" . bin2hex(random_bytes(16)) . "')");
        $this->execute('CREATE TABLE IF NOT EXISTS mammu_queue_outbox_destinations (
            id VARCHAR(128) PRIMARY KEY, binding JSON NOT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=ascii COLLATE=ascii_bin');
        $this->execute('CREATE TABLE IF NOT EXISTS mammu_queue_outbox_generations (
            destination_id VARCHAR(128) NOT NULL, source_id VARCHAR(128) NOT NULL, generation CHAR(32) NOT NULL,
            state VARCHAR(16) NOT NULL, identity JSON NOT NULL, inventory JSON NOT NULL,
            PRIMARY KEY (destination_id,source_id,generation)
        ) ENGINE=InnoDB DEFAULT CHARSET=ascii COLLATE=ascii_bin');
        $this->execute('CREATE TABLE IF NOT EXISTS mammu_queue_outbox_certificates (
            operation_id CHAR(32) PRIMARY KEY, certificate JSON NOT NULL, position INT UNSIGNED NOT NULL DEFAULT 0,
            completed TINYINT NOT NULL DEFAULT 0, copy_verified TINYINT NOT NULL DEFAULT 0, created_at DATETIME(6) NOT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=ascii COLLATE=ascii_bin');
        $this->execute('CREATE TABLE IF NOT EXISTS mammu_queue_outbox_audit (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, operation_id CHAR(32) NULL, event VARCHAR(32) NOT NULL,
            detail JSON NOT NULL, created_at DATETIME(6) NOT NULL, KEY idx_outbox_audit_operation (operation_id,id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin');
    }

    public function down(): void {
        throw new RuntimeException('Autoridade, certificados e barreiras não podem ser removidos automaticamente');
    }
}
