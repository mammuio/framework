<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

final class MammuMonitorCreateQueries extends AbstractMigration {
    public function change(): void {
        $idType = $this->getAdapter()->getAdapterType() === 'sqlite' ? 'integer' : 'biginteger';

        $this->table('mammu_monitor_queries', ['id' => false, 'primary_key' => ['id']])
            ->addColumn('id', $idType, ['null' => false, 'identity' => true])
            ->addColumn('request_id', 'string', ['null' => false, 'limit' => 64])
            ->addColumn('ts', 'datetime', ['null' => false])
            ->addColumn('sql_hash', 'string', ['null' => false, 'limit' => 40])
            ->addColumn('sql_text', 'text', ['null' => false])
            ->addColumn('duration_ms', 'decimal', ['null' => false, 'precision' => 10, 'scale' => 2])
            ->addColumn('connection_name', 'string', ['null' => false, 'limit' => 64])
            ->addColumn('sample_weight', 'decimal', ['null' => false, 'precision' => 12, 'scale' => 4])
            ->addIndex(['request_id'], ['name' => 'idx_mammu_monitor_queries_request_id'])
            ->addIndex(['sql_hash', 'ts'], ['name' => 'idx_mammu_monitor_queries_hash_ts'])
            ->addIndex(['ts'], ['name' => 'idx_mammu_monitor_queries_ts'])
            ->create();
    }
}
