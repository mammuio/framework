<?php

declare(strict_types=1);

namespace Tests\Fixtures\Monitor;

use PDO;

/**
 * Creates the monitor tables in an in-memory SQLite database.
 *
 * The columns follow the `mammu_monitor_*` contract; datetimes are TEXT and
 * decimals are REAL, which is enough for the rollup/pruner/reader tests.
 */
final class SqliteSchema {
    /**
     * @param list<string> $tables subset of tables to create (defaults to all)
     */
    public static function create(PDO $pdo, array $tables = []): void {
        $statements = self::statements();
        $tables = $tables === [] ? array_keys($statements) : $tables;

        foreach ($tables as $table) {
            if (!isset($statements[$table])) {
                continue;
            }

            $pdo->exec($statements[$table]);
        }
    }

    /**
     * @return array<string, string>
     */
    private static function statements(): array {
        return [
            'mammu_monitor_requests' => 'CREATE TABLE IF NOT EXISTS mammu_monitor_requests (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                request_id TEXT NOT NULL,
                ts TEXT NOT NULL,
                method TEXT NOT NULL,
                route TEXT NOT NULL,
                version INTEGER NOT NULL DEFAULT 0,
                status INTEGER NOT NULL,
                duration_ms REAL NOT NULL,
                memory_kb INTEGER NOT NULL DEFAULT 0,
                user_id TEXT,
                env TEXT NOT NULL DEFAULT "testing",
                app_release TEXT,
                dropped_events INTEGER NOT NULL DEFAULT 0,
                sample_weight REAL NOT NULL DEFAULT 1
            )',
            'mammu_monitor_state' => 'CREATE TABLE IF NOT EXISTS mammu_monitor_state (
                name TEXT PRIMARY KEY,
                value TEXT NOT NULL
            )',
            'mammu_monitor_rollups' => 'CREATE TABLE IF NOT EXISTS mammu_monitor_rollups (
                bucket_hour TEXT NOT NULL,
                metric TEXT NOT NULL,
                metric_key TEXT NOT NULL,
                hits REAL NOT NULL,
                errors REAL NOT NULL,
                client_errors REAL NOT NULL DEFAULT 0,
                sum_ms REAL NOT NULL,
                max_ms REAL NOT NULL,
                histogram TEXT NOT NULL,
                sample_text TEXT,
                last_ts TEXT,
                PRIMARY KEY (bucket_hour, metric, metric_key)
            )',
            'mammu_monitor_queries' => 'CREATE TABLE IF NOT EXISTS mammu_monitor_queries (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                request_id TEXT NOT NULL,
                ts TEXT NOT NULL,
                sql_hash TEXT NOT NULL,
                sql_text TEXT NOT NULL,
                duration_ms REAL NOT NULL,
                connection_name TEXT NOT NULL DEFAULT "default",
                sample_weight REAL NOT NULL DEFAULT 1
            )',
            'mammu_monitor_exceptions' => 'CREATE TABLE IF NOT EXISTS mammu_monitor_exceptions (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                request_id TEXT NOT NULL,
                ts TEXT NOT NULL,
                exception_class TEXT NOT NULL,
                message TEXT NOT NULL,
                file TEXT NOT NULL,
                line_no INTEGER NOT NULL,
                trace_hash TEXT NOT NULL,
                trace TEXT NOT NULL,
                sample_weight REAL NOT NULL DEFAULT 1
            )',
            'mammu_monitor_external' => 'CREATE TABLE IF NOT EXISTS mammu_monitor_external (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                request_id TEXT NOT NULL,
                ts TEXT NOT NULL,
                kind TEXT NOT NULL,
                target TEXT NOT NULL,
                duration_ms REAL NOT NULL,
                status INTEGER,
                sample_weight REAL NOT NULL DEFAULT 1
            )',
            'mammu_monitor_executions' => 'CREATE TABLE IF NOT EXISTS mammu_monitor_executions (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                execution_id TEXT NOT NULL,
                correlation_id TEXT NOT NULL,
                parent_execution_id TEXT,
                origin_request_id TEXT,
                kind TEXT NOT NULL,
                name TEXT NOT NULL,
                ts TEXT NOT NULL,
                outcome TEXT NOT NULL,
                exit_code INTEGER,
                duration_ms REAL NOT NULL,
                memory_kb INTEGER NOT NULL DEFAULT 0,
                env TEXT NOT NULL DEFAULT "testing",
                app_release TEXT,
                dropped_events INTEGER NOT NULL DEFAULT 0,
                sample_weight REAL NOT NULL DEFAULT 1
            )',
            'mammu_monitor_execution_queries' => 'CREATE TABLE IF NOT EXISTS mammu_monitor_execution_queries (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                execution_id TEXT NOT NULL,
                ts TEXT NOT NULL,
                sql_hash TEXT NOT NULL,
                sql_text TEXT NOT NULL,
                duration_ms REAL NOT NULL,
                connection_name TEXT NOT NULL DEFAULT "default",
                sample_weight REAL NOT NULL DEFAULT 1
            )',
            'mammu_monitor_execution_exceptions' => 'CREATE TABLE IF NOT EXISTS mammu_monitor_execution_exceptions (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                execution_id TEXT NOT NULL,
                ts TEXT NOT NULL,
                exception_class TEXT NOT NULL,
                message TEXT NOT NULL,
                file TEXT NOT NULL,
                line_no INTEGER NOT NULL,
                trace_hash TEXT NOT NULL,
                trace TEXT NOT NULL,
                sample_weight REAL NOT NULL DEFAULT 1
            )',
            'mammu_monitor_execution_external' => 'CREATE TABLE IF NOT EXISTS mammu_monitor_execution_external (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                execution_id TEXT NOT NULL,
                ts TEXT NOT NULL,
                kind TEXT NOT NULL,
                target TEXT NOT NULL,
                duration_ms REAL NOT NULL,
                status INTEGER,
                sample_weight REAL NOT NULL DEFAULT 1
            )',
        ];
    }
}
