<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

final class MammuMonitorCreateState extends AbstractMigration {
    public function change(): void {
        $this->table('mammu_monitor_state', ['id' => false, 'primary_key' => ['name']])
            ->addColumn('name', 'string', ['null' => false, 'limit' => 64])
            ->addColumn('value', 'string', ['null' => false, 'limit' => 255])
            ->create();
    }
}
