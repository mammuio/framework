<?php

declare(strict_types=1);

use Mammu\Database\Command\ModelAwareMigration;
use Mammu\Database\Command\ModelGenerator;
use Mammu\Database\Command\TableAnalyzer;
use Mammu\Database\PhinxCli;
use Phinx\Db\Table\Column;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Input\InputOption;

test('PhinxCli resolves project root and default config file', function (): void {
    expect(PhinxCli::resolveProjectRoot('/app/consumer/', '/fallback'))->toBe('/app/consumer');
    expect(PhinxCli::resolveProjectRoot('', '/fallback/'))->toBe('/fallback');
    expect(PhinxCli::resolveProjectRoot(null, '/fallback/'))->toBe('/fallback');

    $tempDir = sys_get_temp_dir() . '/mammu-phinx-cli-' . uniqid('', true);
    mkdir($tempDir, 0755, true);

    try {
        expect(PhinxCli::defaultConfigFile($tempDir, '/framework/phinx.php'))->toBe('/framework/phinx.php');

        file_put_contents($tempDir . '/phinx.php', '<?php return [];');
        expect(PhinxCli::defaultConfigFile($tempDir, '/framework/phinx.php'))->toBeNull();
    } finally {
        @unlink($tempDir . '/phinx.php');
        @rmdir($tempDir);
    }
});

test('PhinxCli applies default configuration option to console application', function (): void {
    $app = new Application();
    $app->getDefinition()->addOption(new InputOption('configuration', 'c', InputOption::VALUE_REQUIRED));

    PhinxCli::applyDefaultConfig($app, '/custom/phinx.php');

    expect($app->getDefinition()->getOption('configuration')->getDefault())->toBe('/custom/phinx.php');
});

test('ModelGenerator generates Mammu Model code from Phinx columns', function (): void {
    $generator = new ModelGenerator('/tmp/project');

    $id = (new Column())
        ->setName('id')
        ->setType('integer')
        ->setLimit(11)
        ->setSigned(false)
        ->setNull(false)
        ->setIdentity(true);

    $email = (new Column())
        ->setName('email_address')
        ->setType('string')
        ->setLimit(180)
        ->setNull(false);

    $isActive = (new Column())
        ->setName('is_active')
        ->setType('boolean')
        ->setNull(false);

    $createdAt = (new Column())
        ->setName('created_at')
        ->setType('datetime')
        ->setNull(true);

    $code = $generator->generateModelCode('users', 'App\\Models\\User', [$id, $email, $isActive, $createdAt]);

    expect($code)
        ->toContain('declare(strict_types=1);')
        ->toContain('namespace App\\Models;')
        ->toContain('use Mammu\\Model\\Model;')
        ->toContain('#[Table(\'users\')]')
        ->toContain('class User extends Model')
        ->toContain('#[PrimaryKey]')
        ->toContain("#[Column('id')]")
        ->toContain("#[Type('INT(11) UNSIGNED NOT NULL AUTO_INCREMENT')]")
        ->toContain('public ?int $id = null;')
        ->toContain("#[Column('email_address')]")
        ->toContain('public ?string $emailAddress = null;')
        ->toContain('public ?bool $isActive = null;')
        ->toContain('#[ColumnCreatedDate]')
        ->toContain('public ?string $createdAt = null;');
});

test('Phinx database commands expose expected names and arguments', function (): void {
    $migration = new ModelAwareMigration();
    $generator = new ModelGenerator();
    $analyzer = new TableAnalyzer();

    expect($migration->getName())->toBe('make:migration-from-model')
        ->and($migration->getDefinition()->hasArgument('model'))->toBeTrue();

    expect($generator->getName())->toBe('make:model-from-table')
        ->and($generator->getDefinition()->hasArgument('table'))->toBeTrue()
        ->and($generator->getDefinition()->hasArgument('class'))->toBeTrue();

    expect($analyzer->getName())->toBe('analyze:table-vs-model')
        ->and($analyzer->getDefinition()->hasArgument('table'))->toBeTrue()
        ->and($analyzer->getDefinition()->hasArgument('model'))->toBeTrue()
        ->and($analyzer->getDefinition()->hasOption('output'))->toBeTrue();
});
