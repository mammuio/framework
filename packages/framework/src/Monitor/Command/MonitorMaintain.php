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
use Mammu\Monitor\Pruner;
use Mammu\Monitor\Rollup;
use RuntimeException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

class MonitorMaintain extends Command {
    /** @param array<string, mixed> $dbConfigs */
    public function __construct(private readonly Config $config, private readonly array $dbConfigs = []) {
        parent::__construct();
    }

    protected function configure(): void {
        $this
            ->setName('monitor:maintain')
            ->setDescription('Aggregate and prune Monitor data')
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
            $rawDays = CommandOptions::retentionDays($this->config, 'rawDays');
            $aggregateDays = CommandOptions::retentionDays($this->config, 'aggregateDays');
            $opt = $input->getOption('environment');
            $db = is_string($opt) && $opt !== '' ? $opt : $this->config->database();
            $dbConfig = $this->dbConfigs[$db] ?? null;
            if (!is_array($dbConfig)) {
                throw new RuntimeException("Database '{$db}' not found in db configuration.");
            }
            $pdo = Connection::open($this->config, $this->dbConfigs, $db);
            $dialect = DialectFactory::fromConfig($dbConfig);
            $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));

            // Prune even if aggregation fails, enforcing the hard raw-data retention ceiling.
            $failed = false;
            try {
                $result = (new Rollup($pdo, $dialect))->run($now, $maxHours);
                $output->writeln('Hours aggregated: ' . $result['hours']);
                $output->writeln('Rows written: ' . $result['rows']);
                $output->writeln('Rollup through: ' . ($result['watermark'] ?? 'never'));
                RollupReport::skipped($output, $result['skipped']);
            } catch (Throwable $e) {
                $output->writeln('<error>Monitor aggregation failed: ' . $e::class . MissingTable::suffix($e) . '</error>');
                $failed = true;
            }

            try {
                $pruner = new Pruner($pdo, $dialect);
                $output->writeln('Raw rows deleted: ' . $pruner->pruneRaw($now, $rawDays));
                $output->writeln('Aggregate rows deleted: ' . $pruner->pruneAggregates($now, $aggregateDays));
            } catch (Throwable $e) {
                $output->writeln('<error>Monitor pruning failed: ' . $e::class . MissingTable::suffix($e) . '</error>');
                $failed = true;
            }
            return $failed ? Command::FAILURE : Command::SUCCESS;
        } catch (InvalidArgumentException $e) {
            $output->writeln('<error>' . $e->getMessage() . '</error>');
            return Command::FAILURE;
        } catch (Throwable $e) {
            $output->writeln('<error>Monitor maintenance failed: ' . $e::class . MissingTable::suffix($e) . '</error>');
            return Command::FAILURE;
        }
    }
}
