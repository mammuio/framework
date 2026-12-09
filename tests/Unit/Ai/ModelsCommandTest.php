<?php

declare(strict_types=1);

use Mammu\Ai\Console\ModelsCommand;
use Mammu\Ai\ModelStore;
use Symfony\Component\Console\Tester\CommandTester;

it('reports status and fetches models, failing on unknown names and missing files', function (): void {
    $dir = sys_get_temp_dir() . '/mammu-cmd-' . bin2hex(random_bytes(4));
    $store = new ModelStore(
        $dir,
        ['m' => ['url' => 'https://example.test/m', 'sha256' => hash('sha256', 'x')]],
        static fn (string $url, string $to): bool|int => file_put_contents($to, 'x'),
    );
    $tester = new CommandTester(new ModelsCommand($store));

    expect($tester->execute(['action' => 'status']))->toBe(1)
        ->and($tester->getDisplay())->toContain('m: missing')
        ->and($tester->execute(['action' => 'fetch']))->toBe(0)
        ->and($tester->getDisplay())->toContain('downloaded')
        ->and($tester->execute(['action' => 'status']))->toBe(0)
        ->and($tester->execute(['action' => 'fetch', 'names' => ['zzz']]))->toBe(2);
});
