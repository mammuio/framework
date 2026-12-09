<?php

use Phinx\Migration\AbstractMigration;

final class MammuQueueControls extends AbstractMigration {
    public function up(): void {
        $this->execute('CREATE TABLE IF NOT EXISTS mammu_queue_controls (
            queue VARCHAR(64) PRIMARY KEY, concurrency_limit INT UNSIGNED NOT NULL DEFAULT 0,
            rate_limit INT UNSIGNED NOT NULL DEFAULT 0, window_seconds INT UNSIGNED NOT NULL DEFAULT 60
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin');
        $this->execute('CREATE TABLE IF NOT EXISTS mammu_queue_groups (
            id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
            queue VARCHAR(64) NOT NULL, fail_fast TINYINT NOT NULL, cancelled TINYINT NOT NULL DEFAULT 0,
            created_at DATETIME(6) NOT NULL, KEY idx_queue_group_policy (queue,cancelled,fail_fast)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin');
        $this->execute('CREATE TABLE IF NOT EXISTS mammu_queue_members (
            job_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
            group_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            predecessor_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NULL,
            KEY idx_queue_group (group_id), KEY idx_queue_predecessor (predecessor_id),
            CONSTRAINT fk_queue_member_job FOREIGN KEY (job_id) REFERENCES mammu_queue_jobs(id) ON DELETE CASCADE,
            CONSTRAINT fk_queue_member_group FOREIGN KEY (group_id) REFERENCES mammu_queue_groups(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin');
        // Consulta por fila para rate limit; adição retomável após interrupção de DDL.
        $table = $this->table('mammu_queue_attempts');
        if (!$table->hasIndex(['started_at', 'job_id'])) {
            $table->addIndex(['started_at', 'job_id'], ['name' => 'idx_queue_rate'])->update();
        }
    }

    public function down(): void {
        $this->table('mammu_queue_members')->drop()->save();
        $this->table('mammu_queue_groups')->drop()->save();
        $this->table('mammu_queue_controls')->drop()->save();
        $this->table('mammu_queue_attempts')->removeIndexByName('idx_queue_rate')->update();
    }
}
