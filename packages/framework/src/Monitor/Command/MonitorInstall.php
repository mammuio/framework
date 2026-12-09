<?php

declare(strict_types=1);

namespace Mammu\Monitor\Command;

use Mammu\Monitor\Config;
use Mammu\Monitor\Installer;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

class MonitorInstall extends Command {
    /** @param array<string, mixed> $dbConfigs */
    public function __construct(private readonly Config $config, private readonly array $dbConfigs = []) {
        parent::__construct();
    }

    protected function configure(): void {
        $this
            ->setName('monitor:install')
            ->setDescription('Install the Monitor schema')
            ->addOption(
                'environment',
                'e',
                InputOption::VALUE_REQUIRED,
                'Database key (default: Monitor database)',
            );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int {
        try {
            $opt = $input->getOption('environment');
            $db = is_string($opt) && $opt !== '' ? $opt : $this->config->database();
            (new Installer($this->config, $this->dbConfigs, $db))->install();
            $output->writeln('Monitor tables installed.');
            return Command::SUCCESS;
        } catch (Throwable $e) {
            $output->writeln('<error>Monitor installation failed: ' . $e::class . '</error>');
            return Command::FAILURE;
        }
    }
}
