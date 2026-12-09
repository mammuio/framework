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
use RuntimeException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

class MonitorPrune extends Command {
    /** @param array<string, mixed> $dbConfigs */
    public function __construct(private readonly Config $config, private readonly array $dbConfigs = []) {
        parent::__construct();
    }

    protected function configure(): void {
        $this
            ->setName('monitor:prune')
            ->setDescription('Prune Monitor data outside retention')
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
            $dbConfig = $this->dbConfigs[$db] ?? null;
            if (!is_array($dbConfig)) {
                throw new RuntimeException("Database '{$db}' not found in db configuration.");
            }
            $rawDays = CommandOptions::retentionDays($this->config, 'rawDays');
            $aggregateDays = CommandOptions::retentionDays($this->config, 'aggregateDays');
            $pruner = new Pruner(Connection::open($this->config, $this->dbConfigs, $db), DialectFactory::fromConfig($dbConfig));
            $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
            $deleted = $pruner->pruneRaw($now, $rawDays);
            $output->writeln('Raw rows deleted: ' . $deleted);
            $output->writeln('Aggregate rows deleted: ' . $pruner->pruneAggregates($now, $aggregateDays));
            return Command::SUCCESS;
        } catch (InvalidArgumentException $e) {
            $output->writeln('<error>' . $e->getMessage() . '</error>');
            return Command::FAILURE;
        } catch (Throwable $e) {
            $output->writeln('<error>Monitor pruning failed: ' . $e::class . MissingTable::suffix($e) . '</error>');
            return Command::FAILURE;
        }
    }
}
