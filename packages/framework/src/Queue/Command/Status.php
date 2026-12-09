<?php

declare(strict_types=1);

namespace Mammu\Queue\Command;

use Mammu\Queue\Config;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

final class Status extends Command {
    public function __construct(private readonly CommandContext $context) {
        parent::__construct('queue:status');
    }

    protected function configure(): void {
        $this->setDescription('Report durable Queue operational metrics')
            ->addOption('queue', null, InputOption::VALUE_REQUIRED, 'Queue name', 'default');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int {
        $queue = CommandOptions::required($input, 'queue');
        Config::queueName($queue);
        $output->writeln(json_encode($this->context->store()->status($queue), JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT), OutputInterface::OUTPUT_RAW);
        return self::SUCCESS;
    }
}
