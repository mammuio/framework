<?php

declare(strict_types=1);

namespace Mammu\Queue\Command;

use Mammu\Queue\OutboxInstaller;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

final class OutboxInstall extends Command {
    public function __construct(private readonly CommandContext $context) {
        parent::__construct('queue:outbox:install');
    }

    protected function configure(): void {
        $this->setDescription('Explicitly install the outbox on an origin database')
            ->addOption('source', null, InputOption::VALUE_REQUIRED, 'Origin database key', 'default');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int {
        $source = CommandOptions::required($input, 'source');
        (new OutboxInstaller($this->context->databases(), $source))->install();
        $output->writeln('Outbox installed.');
        return self::SUCCESS;
    }
}
