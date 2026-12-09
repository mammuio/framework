<?php

declare(strict_types=1);

namespace Mammu\Queue\Command;

use Mammu\Queue\OutboxControl;
use Mammu\Queue\OutboxManifest;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

final class Manifest extends Command {
    public function __construct(private readonly CommandContext $context) {
        parent::__construct('queue:outbox:manifest');
    }

    protected function configure(): void {
        $this->setDescription('Save an origin inventory without authorizing compaction')
            ->addOption('source', null, InputOption::VALUE_REQUIRED, 'Origin database key', 'default')
            ->addOption('source-id', null, InputOption::VALUE_REQUIRED, 'Declared stable origin identity')
            ->addOption('generation', null, InputOption::VALUE_REQUIRED, 'Declared origin generation')
            ->addOption('destination-id', null, InputOption::VALUE_REQUIRED, 'Declared target identity')
            ->addOption('output', null, InputOption::VALUE_REQUIRED, 'New manifest file without payloads')
            ->addOption('limit', null, InputOption::VALUE_REQUIRED, 'Maximum entries; larger snapshots are refused', '10000');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int {
        $source = CommandOptions::required($input, 'source');
        $sourceId = CommandOptions::required($input, 'source-id');
        $generation = CommandOptions::required($input, 'generation');
        $destinationId = CommandOptions::required($input, 'destination-id');
        foreach ([$sourceId, $generation, $destinationId] as $identity) {
            OutboxControl::identityName($identity);
        }
        $path = CommandOptions::required($input, 'output');
        CommandOptions::output($path);
        $limit = CommandOptions::number($input, 'limit', 1, 100000);
        $manifest = (new OutboxManifest($this->context->source($source)))->capture($sourceId, $generation, $destinationId, $limit);
        OutboxManifest::save($manifest, $path);
        $output->writeln('Manifest saved: ' . count($manifest['entries']) . ' entries. Does not authorize compaction.');
        return self::SUCCESS;
    }
}
