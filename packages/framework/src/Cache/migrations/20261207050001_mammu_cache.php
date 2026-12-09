<?php

declare(strict_types=1);

use Phinx\Db\Adapter\MysqlAdapter;
use Phinx\Migration\AbstractMigration;

final class MammuCache extends AbstractMigration {
    public function change(): void {
        $this->table('mammu_cache_items', ['id' => false, 'primary_key' => ['item_id']])
            ->addColumn('item_id', 'string', ['limit' => 255, 'null' => false, 'collation' => 'ascii_bin', 'encoding' => 'ascii'])
            ->addColumn('item_data', 'blob', ['limit' => MysqlAdapter::BLOB_MEDIUM, 'null' => false])
            ->addColumn('item_lifetime', 'integer', ['signed' => false, 'null' => true])
            ->addColumn('item_time', 'integer', ['signed' => false, 'null' => false])
            ->addIndex(['item_time'])
            ->create();

        $this->table('mammu_cache_locks', ['id' => false, 'primary_key' => ['key_id']])
            ->addColumn('key_id', 'string', ['limit' => 64, 'null' => false, 'collation' => 'ascii_bin', 'encoding' => 'ascii'])
            ->addColumn('key_token', 'string', ['limit' => 44, 'null' => false, 'collation' => 'ascii_bin', 'encoding' => 'ascii'])
            ->addColumn('key_expiration', 'integer', ['signed' => false, 'null' => false])
            ->addIndex(['key_expiration'])
            ->create();
    }
}
