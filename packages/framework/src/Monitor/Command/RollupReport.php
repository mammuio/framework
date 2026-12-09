<?php

declare(strict_types=1);

namespace Mammu\Monitor\Command;

use Symfony\Component\Console\Output\OutputInterface;

final class RollupReport {
    public static function skipped(OutputInterface $output, int $skipped): void {
        if ($skipped < 1) {
            return;
        }
        $output->writeln("Hours skipped: {$skipped}");
        $output->writeln(
            '<comment>Warning: hours skipped due to integrity violations have no aggregates; '
            . 'their raw rows remain until pruning.</comment>',
        );
    }
}
