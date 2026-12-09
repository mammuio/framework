<?php

declare(strict_types=1);

namespace Mammu\Monitor\Command;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use Mammu\Database\Dialect\DialectFactory;
use Mammu\Monitor\Config;
use Mammu\Monitor\Connection;
use Mammu\Monitor\MissingTable;
use Mammu\Monitor\Rollup;
use RuntimeException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

class MonitorRollup extends Command {
    /** @param array<string, mixed> $dbConfigs */
    public function __construct(private readonly Config $config, private readonly array $dbConfigs = []) {
        parent::__construct();
    }

    protected function configure(): void {
        $this
            ->setName('monitor:rollup')
            ->setDescription('Aggregate Monitor data by hour')
            ->addOption(
                'environment',
                'e',
                InputOption::VALUE_REQUIRED,
                'Database key (default: Monitor database)',
            )
            ->addOption(
                'max-hours',
                null,
                InputOption::VALUE_REQUIRED,
                'Maximum hours aggregated per invocation',
                '48',
            );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int {
        try {
            $maxHours = CommandOptions::maxHours($input->getOption('max-hours'));
            $opt = $input->getOption('environment');
            $db = is_string($opt) && $opt !== '' ? $opt : $this->config->database();
            $dbConfig = $this->dbConfigs[$db] ?? null;
            if (!is_array($dbConfig)) {
                throw new RuntimeException("Database '{$db}' not found in db configuration.");
            }
            $rollup = new Rollup(Connection::open($this->config, $this->dbConfigs, $db), DialectFactory::fromConfig($dbConfig));
            $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
            $result = $rollup->run($now, $maxHours);
            $output->writeln('Hours aggregated: ' . $result['hours']);
            $output->writeln('Rows written: ' . $result['rows']);
            $output->writeln('Rollup through: ' . ($result['watermark'] ?? 'never'));
            RollupReport::skipped($output, $result['skipped']);
            return Command::SUCCESS;
        } catch (InvalidArgumentException $e) {
            $output->writeln('<error>' . $e->getMessage() . '</error>');
            return Command::FAILURE;
        } catch (Throwable $e) {
            $output->writeln('<error>Monitor aggregation failed: ' . $e::class . MissingTable::suffix($e) . '</error>');
            return Command::FAILURE;
        }
    }
}
