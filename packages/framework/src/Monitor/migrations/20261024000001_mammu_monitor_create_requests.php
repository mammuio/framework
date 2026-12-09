<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

final class MammuMonitorCreateRequests extends AbstractMigration {
    public function change(): void {
        $idType = $this->getAdapter()->getAdapterType() === 'sqlite' ? 'integer' : 'biginteger';

        $this->table('mammu_monitor_requests', ['id' => false, 'primary_key' => ['id']])
            ->addColumn('id', $idType, ['null' => false, 'identity' => true])
            ->addColumn('request_id', 'string', ['null' => false, 'limit' => 64])
            ->addColumn('ts', 'datetime', ['null' => false])
            ->addColumn('method', 'string', ['null' => false, 'limit' => 10])
            ->addColumn('route', 'string', ['null' => false, 'limit' => 191])
            ->addColumn('version', 'integer', ['null' => false, 'default' => 0])
            ->addColumn('status', 'integer', ['null' => false])
            ->addColumn('duration_ms', 'decimal', ['null' => false, 'precision' => 10, 'scale' => 2])
            ->addColumn('memory_kb', 'integer', ['null' => false])
            ->addColumn('user_id', 'string', ['limit' => 64, 'null' => true])
            ->addColumn('env', 'string', ['null' => false, 'limit' => 20])
            ->addColumn('app_release', 'string', ['limit' => 64, 'null' => true])
            ->addColumn('dropped_events', 'integer', ['null' => false, 'default' => 0])
            ->addColumn('sample_weight', 'decimal', ['null' => false, 'precision' => 12, 'scale' => 4])
            ->addIndex(['ts'], ['name' => 'idx_mammu_monitor_requests_ts'])
            ->addIndex(['route', 'ts'], ['name' => 'idx_mammu_monitor_requests_route_ts'])
            ->addIndex(['request_id'], ['name' => 'idx_mammu_monitor_requests_request_id'])
            ->create();
    }
}
