<?php

declare(strict_types=1);

use Mammu\Console\ModuleInstall;
use Mammu\Foundation\ConfigRepository;
use Mammu\Module\Module;
use Mammu\Module\Registry;
use Symfony\Component\Console\Tester\CommandTester;

it('keeps registration and description separate from explicit installation', function (): void {
    $calls = [];
    $module = new Module(
        'custom',
        ['schemaInstall'],
        static fn (): bool => false,
        static fn (): string => 'not checked',
        function (?string $environment) use (&$calls): void { $calls[] = $environment; },
    );
    $registry = new Registry();
    $registry->register($module);
    expect($calls)->toBe([])->and($registry->describe()[0]['enabled'])->toBeFalse();
    $registry->get('custom')->install('deployment');
    expect($calls)->toBe(['deployment'])->and($module->describe()['enabled'])->toBeFalse();
    expect(fn () => $registry->register($module))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $registry->get('unknown'))->toThrow(InvalidArgumentException::class);
});

it('describes all defaults without opening invalid database connections or invoking registries', function (): void {
    $repository = new ConfigRepository([
        'db' => ['default' => ['password' => 'never-print-this', 'driver' => 'unavailable']],
        'settings' => [
            'queue' => ['enabled' => true, 'registry' => static function (): never { throw new RuntimeException('not local'); }],
            'scheduler' => ['enabled' => true],
        ],
    ]);
    $modules = Registry::defaults($repository)->describe();
    expect(array_column($modules, 'name'))->toBe(['monitor', 'queue', 'scheduler', 'events', 'cache'])
        ->and($modules[1]['enabled'])->toBeTrue()
        ->and(json_encode($modules))->not->toContain('never-print-this');
});

it('names the missing composer packages instead of failing with a generic error', function (): void {
    $installed = false;
    $module = new Module(
        'needy',
        ['schemaInstall'],
        static fn (): bool => true,
        static fn (): string => 'needs things',
        function () use (&$installed): void { $installed = true; },
        ['vendor/present' => Module::class, 'vendor/absent-one' => 'Vendor\\Absent\\One', 'vendor/absent-two' => 'Vendor\\Absent\\Two'],
    );
    $registry = new Registry();
    $registry->register($module);

    expect($module->missingPackages())->toBe(['vendor/absent-one', 'vendor/absent-two'])
        ->and($module->describe()['diagnostic'])->toContain('composer require vendor/absent-one vendor/absent-two');

    $tester = new CommandTester(new ModuleInstall($registry));
    $status = $tester->execute(['module' => 'needy']);

    expect($status)->toBe(1)
        ->and($tester->getDisplay())->toContain('composer require vendor/absent-one vendor/absent-two')
        ->and($installed)->toBeFalse();
});

it('keeps declaring no missing packages when everything a module needs is installed', function (): void {
    $module = new Module('ready', [], static fn (): bool => true, static fn (): string => 'ok', static function (): void {}, ['vendor/present' => Module::class]);

    expect($module->missingPackages())->toBe([])
        ->and($module->describe()['diagnostic'])->toBe('ok');
});
