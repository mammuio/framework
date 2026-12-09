<?php

declare(strict_types=1);

namespace Mammu\Queue\Command;

use Mammu\Queue\OutboxRelay;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

final class Relay extends Command {
    public function __construct(private readonly CommandContext $context) {
        parent::__construct('queue:outbox:relay');
    }

    protected function configure(): void {
        $this->setDescription('Publish a finite outbox batch to a durable Queue')
            ->addOption('source', null, InputOption::VALUE_REQUIRED, 'Origin database key', 'default')
            ->addOption('limit', null, InputOption::VALUE_REQUIRED, 'Maximum publications', '100');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int {
        $source = CommandOptions::required($input, 'source');
        $limit = CommandOptions::number($input, 'limit', 1, 10000);
        $config = $this->context->durableConfig();
        $relay = new OutboxRelay($this->context->source($source), $this->context->store(), $config);
        $output->writeln('Published: ' . $relay->run($limit));
        return self::SUCCESS;
    }
}
