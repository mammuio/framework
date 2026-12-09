<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

final class MammuMonitorCreateExecutions extends AbstractMigration {
    public function change(): void {
        $idType = $this->getAdapter()->getAdapterType() === 'sqlite' ? 'integer' : 'biginteger';
        $this->table('mammu_monitor_executions', ['id' => false, 'primary_key' => ['id']])
            ->addColumn('id', $idType, ['null' => false, 'identity' => true])
            ->addColumn('execution_id', 'string', ['null' => false, 'limit' => 32])
            ->addColumn('correlation_id', 'string', ['null' => false, 'limit' => 64])
            ->addColumn('parent_execution_id', 'string', ['null' => true, 'limit' => 32])
            ->addColumn('origin_request_id', 'string', ['null' => true, 'limit' => 64])
            ->addColumn('kind', 'string', ['null' => false, 'limit' => 16])
            ->addColumn('name', 'string', ['null' => false, 'limit' => 191])
            ->addColumn('ts', 'datetime', ['null' => false])
            ->addColumn('outcome', 'string', ['null' => false, 'limit' => 16])
            ->addColumn('exit_code', 'integer', ['null' => true])
            ->addColumn('duration_ms', 'decimal', ['null' => false, 'precision' => 10, 'scale' => 2])
            ->addColumn('memory_kb', 'integer', ['null' => false])
            ->addColumn('env', 'string', ['null' => false, 'limit' => 20])
            ->addColumn('app_release', 'string', ['null' => true, 'limit' => 64])
            ->addColumn('dropped_events', 'integer', ['null' => false, 'default' => 0])
            ->addColumn('sample_weight', 'decimal', ['null' => false, 'precision' => 12, 'scale' => 4])
            ->addIndex(['execution_id'], ['name' => 'idx_mammu_exec_id', 'unique' => true])
            ->addIndex(['ts'], ['name' => 'idx_mammu_exec_ts'])
            ->addIndex(['correlation_id', 'ts'], ['name' => 'idx_mammu_exec_correlation_ts'])
            ->addIndex(['origin_request_id', 'ts'], ['name' => 'idx_mammu_exec_origin_ts'])
            ->addIndex(['kind', 'name', 'ts'], ['name' => 'idx_mammu_exec_name_ts'])
            ->create();
    }
}
