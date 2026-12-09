<?php

declare(strict_types=1);

namespace Mammu\Monitor\Command;

use Mammu\Database\Dialect\DialectFactory;
use Mammu\Monitor\Config;
use Mammu\Monitor\Connection;
use Mammu\Monitor\Installer;
use Mammu\Monitor\Watermark;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

class MonitorStatus extends Command {
    /** @param array<string, mixed> $dbConfigs */
    public function __construct(private readonly Config $config, private readonly array $dbConfigs = []) {
        parent::__construct();
    }

    protected function configure(): void {
        $this
            ->setName('monitor:status')
            ->setDescription('Show Monitor installation and rollup status')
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
            $installer = new Installer($this->config, $this->dbConfigs, $db);
            $output->writeln('Database: ' . $installer->database());
            $output->writeln('Installed: ' . ($installer->isInstalled() ? 'yes' : 'no'));
            $output->writeln('Monitor enabled: ' . ($this->config->enabled() ? 'yes' : 'no'));
            $output->writeln('Rollup through: ' . ($this->watermark($db) ?? 'never'));
            return Command::SUCCESS;
        } catch (Throwable $e) {
            $output->writeln('<error>Monitor status failed: ' . $e::class . '</error>');
            return Command::FAILURE;
        }
    }

    private function watermark(string $db): ?string {
        $dbConfig = $this->dbConfigs[$db] ?? null;
        if (!is_array($dbConfig)) {
            return null;
        }
        return (new Watermark(
            Connection::open($this->config, $this->dbConfigs, $db),
            DialectFactory::fromConfig($dbConfig),
        ))->read();
    }
}
