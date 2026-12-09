<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

final class MammuMonitorCreateExceptions extends AbstractMigration {
    public function change(): void {
        $idType = $this->getAdapter()->getAdapterType() === 'sqlite' ? 'integer' : 'biginteger';

        $this->table('mammu_monitor_exceptions', ['id' => false, 'primary_key' => ['id']])
            ->addColumn('id', $idType, ['null' => false, 'identity' => true])
            ->addColumn('request_id', 'string', ['null' => false, 'limit' => 64])
            ->addColumn('ts', 'datetime', ['null' => false])
            ->addColumn('exception_class', 'string', ['null' => false, 'limit' => 191])
            ->addColumn('message', 'string', ['null' => false, 'limit' => 500])
            ->addColumn('file', 'string', ['null' => false, 'limit' => 255])
            ->addColumn('line_no', 'integer', ['null' => false])
            ->addColumn('trace_hash', 'string', ['null' => false, 'limit' => 40])
            ->addColumn('trace', 'text', ['null' => false])
            ->addColumn('sample_weight', 'decimal', ['null' => false, 'precision' => 12, 'scale' => 4])
            ->addIndex(['ts'], ['name' => 'idx_mammu_monitor_exceptions_ts'])
            ->addIndex(['trace_hash', 'ts'], ['name' => 'idx_mammu_monitor_exceptions_hash_ts'])
            ->addIndex(['request_id'], ['name' => 'idx_mammu_monitor_exceptions_request_id'])
            ->create();
    }
}
