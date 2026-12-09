<?php

declare(strict_types=1);

namespace Mammu\Console;

use Mammu\Monitor\Config;
use PDO;
use Phinx\Console\PhinxApplication;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

final class Doctor extends Command {
    public function __construct(private readonly Config $config) {
        parent::__construct('doctor');
        $this->setDescription('Inspect local dependencies without connecting to services');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int {
        $output->writeln('PHP: ' . PHP_VERSION . ' (' . PHP_SAPI . ')');
        $output->writeln('PDO drivers: ' . implode(', ', PDO::getAvailableDrivers()));
        $output->writeln('Phinx: ' . (class_exists(PhinxApplication::class) ? 'available' : 'not installed'));
        $output->writeln('Signals: ' . (extension_loaded('pcntl') ? 'available' : 'not installed'));
        $output->writeln('Command monitoring: ' . ($this->config->enabled()
            && $this->config->get('executions.enabled') === true ? 'enabled' : 'disabled'));
        $output->writeln('Modules: use module:list; schemas are not checked by doctor.');

        return self::SUCCESS;
    }
}
