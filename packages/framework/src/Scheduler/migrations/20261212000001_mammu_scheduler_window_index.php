<?php

use Phinx\Migration\AbstractMigration;

/**
 * Index for the observability window queries (`scheduled_at >= now - 24h`, newest first) on the occurrence ledger.
 */
final class MammuSchedulerWindowIndex extends AbstractMigration {
    public function up(): void {
        if ($this->getAdapter()->getAdapterType() !== 'mysql') {
            throw new RuntimeException('Scheduler requires MySQL >= 8.4');
        }

        $table = $this->table('mammu_scheduler_occurrences');

        if (!$table->hasIndexByName('idx_scheduler_window')) {
            $this->execute('ALTER TABLE mammu_scheduler_occurrences ADD KEY idx_scheduler_window (scope, scheduled_at, id)');
        }
    }

    public function down(): void {
        $this->execute('ALTER TABLE mammu_scheduler_occurrences DROP KEY idx_scheduler_window');
    }
}
