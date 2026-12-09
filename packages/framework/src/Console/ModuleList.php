<?php

declare(strict_types=1);

namespace Mammu\Console;

use Mammu\Module\Registry;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

final class ModuleList extends Command {
    public function __construct(private Registry $registry) {
        parent::__construct();
    }

    protected function configure(): void {
        $this->setName('module:list')->setDescription('List registered capabilities without service connections');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int {
        foreach ($this->registry->describe() as $module) {
            $output->writeln(OutputFormatter::escape($module['name'] . ': '
                . ($module['enabled'] ? 'enabled' : 'disabled') . ' | '
                . implode(', ', $module['capabilities']) . ' | ' . $module['diagnostic']));
        }
        return self::SUCCESS;
    }
}
