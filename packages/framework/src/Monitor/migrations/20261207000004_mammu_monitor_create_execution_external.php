<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

final class MammuMonitorCreateExecutionExternal extends AbstractMigration {
    public function change(): void {
        $idType = $this->getAdapter()->getAdapterType() === 'sqlite' ? 'integer' : 'biginteger';

        $this->table('mammu_monitor_execution_external', ['id' => false, 'primary_key' => ['id']])
            ->addColumn('id', $idType, ['null' => false, 'identity' => true])
            ->addColumn('execution_id', 'string', ['null' => false, 'limit' => 32])
            ->addColumn('ts', 'datetime', ['null' => false])
            ->addColumn('kind', 'string', ['null' => false, 'limit' => 16])
            ->addColumn('target', 'string', ['null' => false, 'limit' => 191])
            ->addColumn('duration_ms', 'decimal', ['null' => false, 'precision' => 10, 'scale' => 2])
            ->addColumn('status', 'integer', ['null' => true])
            ->addColumn('sample_weight', 'decimal', ['null' => false, 'precision' => 12, 'scale' => 4])
            ->addIndex(['execution_id'], ['name' => 'idx_mammu_exec_external_execution_id'])
            ->addIndex(['ts'], ['name' => 'idx_mammu_exec_external_ts'])
            ->addIndex(['kind', 'target', 'ts'], ['name' => 'idx_mammu_exec_external_kind_target_ts'])
            ->create();
    }
}
