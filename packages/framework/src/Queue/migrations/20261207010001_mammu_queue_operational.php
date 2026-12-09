<?php

use Phinx\Migration\AbstractMigration;

final class MammuQueueOperational extends AbstractMigration {
    public function up(): void {
        // SQL específico do driver operacional declarado; nunca executar em outro adapter.
        if ($this->getAdapter()->getAdapterType() !== 'mysql') {
            throw new RuntimeException('Queue schema requer MySQL >= 8.4');
        }
        $this->execute('CREATE TABLE IF NOT EXISTS mammu_queue_jobs (
            id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
            name VARCHAR(64) NOT NULL, version SMALLINT UNSIGNED NOT NULL,
            queue VARCHAR(64) NOT NULL, priority SMALLINT NOT NULL,
            payload JSON NOT NULL, correlation_id VARCHAR(64) NOT NULL,
            parent_execution_id CHAR(32) NULL, origin_request_id VARCHAR(64) NULL,
            state VARCHAR(16) NOT NULL, available_at DATETIME(6) NOT NULL,
            attempt SMALLINT UNSIGNED NOT NULL DEFAULT 0, max_attempts SMALLINT UNSIGNED NOT NULL,
            timeout_seconds INT UNSIGNED NOT NULL,
            token CHAR(32) NULL, worker_id CHAR(32) NULL, lease_until DATETIME(6) NULL,
            cancel_requested TINYINT NOT NULL DEFAULT 0,
            dedup_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
            created_at DATETIME(6) NOT NULL, finished_at DATETIME(6) NULL,
            UNIQUE KEY uq_queue_dedup (dedup_hash),
            KEY idx_queue_reserve (queue,state,priority DESC,available_at,id),
            KEY idx_queue_lease (state,lease_until), KEY idx_queue_retention (state,finished_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin');
        $this->execute('CREATE TABLE IF NOT EXISTS mammu_queue_attempts (
            execution_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
            job_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            attempt SMALLINT UNSIGNED NOT NULL, worker_id CHAR(32) NOT NULL, token CHAR(32) NOT NULL,
            started_at DATETIME(6) NOT NULL, finished_at DATETIME(6) NULL,
            wait_ms BIGINT UNSIGNED NOT NULL, duration_ms BIGINT UNSIGNED NULL,
            outcome VARCHAR(16) NOT NULL, reason VARCHAR(32) NULL,
            UNIQUE KEY uq_queue_attempt (job_id,attempt), KEY idx_queue_attempt_finish (finished_at,outcome),
            CONSTRAINT fk_queue_attempt_job FOREIGN KEY (job_id) REFERENCES mammu_queue_jobs(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin');
        $this->execute('CREATE TABLE IF NOT EXISTS mammu_queue_workers (
            id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
            queue VARCHAR(64) NOT NULL, pid INT UNSIGNED NOT NULL,
            started_at DATETIME(6) NOT NULL, heartbeat_at DATETIME(6) NOT NULL, stopped_at DATETIME(6) NULL,
            processed INT UNSIGNED NOT NULL DEFAULT 0, KEY idx_queue_worker_heartbeat (heartbeat_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin');
    }

    public function down(): void {
        $this->table('mammu_queue_attempts')->drop()->save();
        $this->table('mammu_queue_workers')->drop()->save();
        $this->table('mammu_queue_jobs')->drop()->save();
    }
}
