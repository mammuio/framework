<?php

declare(strict_types=1);

use Mammu\Enum\DbDriver;
use Mammu\Monitor\AutoMigrator;
use Mammu\Monitor\Config;
use Mammu\Monitor\Installer;
use Mammu\Monitor\Monitor;
use Mammu\Monitor\MonitorSchema;

beforeEach(function (): void {
    $this->dbFile = tempnam(sys_get_temp_dir(), 'mammu-schema-');
    $this->config = Config::fromArray(['enabled' => true, 'sample' => ['normal' => 1]]);
    $this->dbConfigs = ['default' => ['driver' => DbDriver::SQLite, 'database' => $this->dbFile]];
    $this->installer = new Installer($this->config, $this->dbConfigs);
    $this->pdo = new PDO('sqlite:' . $this->dbFile);
});

afterEach(function (): void {
    unlink($this->dbFile);
});

it('installs all bundled migrations idempotently without touching application history', function (): void {
    $this->pdo->exec('CREATE TABLE phinxlog (marker TEXT)');
    $this->pdo->exec("INSERT INTO phinxlog VALUES ('application')");
    expect($this->installer->isInstalled())->toBeFalse();

    $this->installer->install();
    $this->installer->install();

    expect($this->installer->isInstalled())->toBeTrue()
        ->and((int) $this->pdo->query('SELECT COUNT(*) FROM mammu_monitor_migrations')->fetchColumn())->toBe(11)
        ->and($this->pdo->query('SELECT marker FROM phinxlog')->fetchColumn())->toBe('application');

    foreach (MonitorSchema::TABLES as $table) {
        expect((int) $this->pdo->query('SELECT COUNT(*) FROM ' . $table)->fetchColumn())->toBe(0);
    }
});

it('rejects missing and incomplete database configuration', function (): void {
    expect(fn () => (new Installer($this->config, []))->install())->toThrow(RuntimeException::class)
        ->and(fn () => (new Installer($this->config, ['default' => []]))->install())
        ->toThrow(RuntimeException::class);
});

it('refuses automatic installation in production environments', function (string $env): void {
    $migrator = new AutoMigrator($this->installer, $env);
    expect($migrator->run())->toBe(AutoMigrator::REFUSED)
        ->and($migrator->lastError())->toBeNull()
        ->and($this->installer->isInstalled())->toBeFalse();
})->with(['prd', 'prod', 'production', 'PRODUCTION']);

it('installs automatically and rechecks the schema under the lock', function (): void {
    $migrator = new AutoMigrator($this->installer, 'testing');
    expect($migrator->run())->toBe(AutoMigrator::MIGRATED)
        ->and($migrator->run())->toBe(AutoMigrator::MIGRATED)
        ->and($migrator->lastError())->toBeNull()
        ->and($this->installer->isInstalled())->toBeTrue();
});

it('does not block or migrate when another process owns the lock', function (): void {
    $dir = sys_get_temp_dir() . '/mammu-lock-' . bin2hex(random_bytes(8));
    mkdir($dir);
    $path = $dir . '/mammu-monitor-' . md5('default') . '.lock';
    $handle = fopen($path, 'c');
    flock($handle, LOCK_EX);

    try {
        $migrator = new AutoMigrator($this->installer, 'testing', $dir);
        expect($migrator->run())->toBe(AutoMigrator::LOCKED)
            ->and($migrator->lastError())->toBeNull()
            ->and($this->installer->isInstalled())->toBeFalse();
    } finally {
        flock($handle, LOCK_UN);
        fclose($handle);
        unlink($path);
        rmdir($dir);
    }
});

it('reports filesystem and database failures without leaking configuration', function (): void {
    $migrator = new AutoMigrator($this->installer, 'testing', $this->dbFile . '/missing');
    expect($migrator->run())->toBe(AutoMigrator::UNAVAILABLE)
        ->and($migrator->lastError())->toBe('Unable to open Monitor migration lock.');
    $migrator = new AutoMigrator(new Installer($this->config, []), 'testing');
    expect($migrator->run())->toBe(AutoMigrator::UNAVAILABLE)
        ->and($migrator->lastError())->toBe('Monitor migration failed: RuntimeException');
});

it('installs and retries a failed telemetry batch only with explicit opt-in', function (): void {
    $config = Config::fromArray([
        'enabled' => true, 'autoMigrate' => true, 'sample' => ['normal' => 1],
    ]);
    $monitor = new Monitor($config, $this->dbConfigs, environment: 'testing');
    $monitor->boot('GET');
    $monitor->flush(200);

    expect($this->installer->isInstalled())->toBeTrue()
        ->and((int) $this->pdo->query('SELECT COUNT(*) FROM mammu_monitor_requests')->fetchColumn())->toBe(1);
});

it('keeps automatic schema changes disabled by default', function (): void {
    $monitor = new Monitor($this->config, $this->dbConfigs, environment: 'testing');
    $monitor->boot('GET');
    $monitor->flush(200);

    expect($this->installer->isInstalled())->toBeFalse();
});
