<?php

use Phinx\Migration\AbstractMigration;

final class MammuQueueOutboxFencing extends AbstractMigration {
    public function up(): void {
        $this->execute('CREATE TABLE IF NOT EXISTS mammu_queue_outbox_binding (
            singleton TINYINT PRIMARY KEY, binding JSON NULL
        ) ENGINE=InnoDB');
        $this->execute('INSERT IGNORE INTO mammu_queue_outbox_binding VALUES (1,NULL)');
        $table = $this->table('mammu_queue_outbox_receipts');
        if (!$table->hasColumn('source_id')) {
            $table->addColumn('source_id', 'string', ['limit' => 128, 'null' => true])->update();
        }
        if (!$table->hasColumn('generation')) {
            $table->addColumn('generation', 'string', ['limit' => 32, 'null' => true])->update();
        }
        if (!$table->hasIndex(['source_id', 'generation', 'id'])) {
            $table->addIndex(['source_id', 'generation', 'id'], ['name' => 'idx_outbox_generation'])->update();
        }
    }

    public function down(): void {
        throw new RuntimeException('Binding e metadados de fencing não podem ser removidos automaticamente');
    }
}
