<?php

use Phinx\Migration\AbstractMigration;

/**
 * The queue panel aggregates attempts of the last hour by `started_at`; without this index that read scans the whole
 * attempt ledger.
 */
final class MammuQueueAttemptStartedIndex extends AbstractMigration {
    public function up(): void {
        if ($this->getAdapter()->getAdapterType() !== 'mysql') {
            throw new RuntimeException('Queue requires MySQL >= 8.4');
        }

        $table = $this->table('mammu_queue_attempts');

        if (!$table->hasIndexByName('idx_queue_attempt_started')) {
            $this->execute('ALTER TABLE mammu_queue_attempts ADD KEY idx_queue_attempt_started (started_at)');
        }
    }

    public function down(): void {
        $this->execute('ALTER TABLE mammu_queue_attempts DROP KEY idx_queue_attempt_started');
    }
}
