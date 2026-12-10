<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * Adds the weighted 4xx count to the hourly rollup so authentication failures, 404s and validation errors are
 * visible next to 5xx. Existing rows keep 0 (they were aggregated before the column existed).
 */
final class MammuMonitorRollupsClientErrors extends AbstractMigration {
    public function change(): void {
        $this->table('mammu_monitor_rollups')
            ->addColumn('client_errors', 'decimal', ['null' => false, 'default' => 0, 'precision' => 14, 'scale' => 4, 'after' => 'errors'])
            ->update();
    }
}
