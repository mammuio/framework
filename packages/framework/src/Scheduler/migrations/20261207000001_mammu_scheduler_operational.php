<?php

use Phinx\Migration\AbstractMigration;

final class MammuSchedulerOperational extends AbstractMigration {
    public function up(): void {
        if ($this->getAdapter()->getAdapterType() !== 'mysql') {
            throw new RuntimeException('Scheduler requer MySQL >= 8.4');
        }
        $this->execute('CREATE TABLE IF NOT EXISTS mammu_scheduler_scopes (
            scope VARCHAR(64) PRIMARY KEY, cursor_at DATETIME NULL,
            instance_id CHAR(32) NULL, heartbeat_at DATETIME(6) NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin');
        $this->execute('CREATE TABLE IF NOT EXISTS mammu_scheduler_occurrences (
            id CHAR(64) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
            scope VARCHAR(64) NOT NULL, task_id VARCHAR(64) NOT NULL, task_version SMALLINT UNSIGNED NOT NULL,
            scheduled_at DATETIME NOT NULL, category VARCHAR(64) NOT NULL, priority SMALLINT NOT NULL,
            definition JSON NOT NULL, trigger_kind VARCHAR(16) NOT NULL, actor VARCHAR(128) NULL, reason VARCHAR(512) NULL,
            parent_id CHAR(64) NULL, instance_id CHAR(32) NOT NULL,
            state VARCHAR(16) NOT NULL, job_id CHAR(32) NULL, correlation_id CHAR(32) NOT NULL,
            cancel_requested TINYINT NOT NULL DEFAULT 0, snapshot JSON NULL,
            created_at DATETIME(6) NOT NULL, updated_at DATETIME(6) NOT NULL,
            notified_at DATETIME(6) NULL,
            KEY idx_scheduler_pending (scope,state,scheduled_at,priority,id),
            KEY idx_scheduler_task (scope,task_id,task_version,scheduled_at),
            KEY idx_scheduler_category (scope,category,state),
            KEY idx_scheduler_job (job_id), KEY idx_scheduler_notice (scope,notified_at,state)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin');
        $this->execute('CREATE TABLE IF NOT EXISTS mammu_scheduler_reports (
            execution_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
            job_id CHAR(32) NOT NULL, result JSON NOT NULL, logs JSON NOT NULL, created_at DATETIME(6) NOT NULL,
            KEY idx_scheduler_report_job (job_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin');
        $this->execute('CREATE TABLE IF NOT EXISTS mammu_scheduler_actions (
            id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
            occurrence_id CHAR(64) NOT NULL, action VARCHAR(16) NOT NULL,
            actor VARCHAR(128) NOT NULL, reason VARCHAR(512) NOT NULL, created_at DATETIME(6) NOT NULL,
            KEY idx_scheduler_action_occurrence (occurrence_id,created_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin');
    }

    public function down(): void {
        throw new RuntimeException('Histórico/identidades Scheduler não podem ser removidos automaticamente');
    }
}
