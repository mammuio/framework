<?php

declare(strict_types=1);

namespace Mammu\Console;

use Mammu\Module\Registry;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\{InputArgument, InputInterface, InputOption};
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

final class ModuleInstall extends Command {
    public function __construct(private Registry $registry) {
        parent::__construct();
    }

    protected function configure(): void {
        $this->setName('module:install')->setDescription('Install a registered module schema without enabling it')
            ->addArgument('module', InputArgument::REQUIRED, 'Name registered in module:list')
            ->addOption('environment', 'e', InputOption::VALUE_REQUIRED, 'Database key in db configuration');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int {
        try {
            $module = $this->registry->get((string) $input->getArgument('module'));
            $missing = $module->missingPackages();
            if ($missing !== []) {
                $output->writeln('<error>Module ' . OutputFormatter::escape($module->name) . ' needs packages that are not installed.</error>');
                $output->writeln('Run: composer require ' . OutputFormatter::escape(implode(' ', $missing)));

                return self::FAILURE;
            }
            $environment = $input->getOption('environment');
            $module->install(is_string($environment) && $environment !== '' ? $environment : null);
            $output->writeln('Schema installed: ' . $module->name . '. Activation remains in settings.' . $module->name . '.');
            return self::SUCCESS;
        } catch (Throwable $e) {
            $output->writeln('<error>Module installation failed (' . OutputFormatter::escape($e::class) . ').</error>');
            return self::FAILURE;
        }
    }
}
