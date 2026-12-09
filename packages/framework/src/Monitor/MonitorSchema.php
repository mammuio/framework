<?php

declare(strict_types=1);

namespace Mammu\Monitor;

/**
 * Monitor table contract.
 *
 * Table names keep the legacy `mammu_monitor_` prefix because they are an
 * external database contract shared with existing PSF installations.
 */
final class MonitorSchema {
    public const MIGRATION_TABLE = 'mammu_monitor_migrations';

    /** @var list<string> */
    public const EXECUTION_TABLES = [
        'mammu_monitor_executions',
        'mammu_monitor_execution_queries',
        'mammu_monitor_execution_exceptions',
        'mammu_monitor_execution_external',
    ];

    /** @var list<string> */
    public const TABLES = [
        'mammu_monitor_requests',
        'mammu_monitor_state',
        'mammu_monitor_rollups',
        'mammu_monitor_queries',
        'mammu_monitor_exceptions',
        'mammu_monitor_external',
        ...self::EXECUTION_TABLES,
    ];
}
