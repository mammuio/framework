<?php

declare(strict_types=1);

namespace Mammu\Ai\Console;

use Mammu\Ai\ModelStore;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

/**
 * `ai:models status|fetch [name...]`: reports and downloads pinned model files. Consumers register a subclass (or an
 * instance) through `settings.console.commands`, passing the store built from their own manifest.
 */
class ModelsCommand extends Command {
    public function __construct(private readonly ModelStore $store) {
        parent::__construct();
    }

    protected function configure(): void {
        $this->setName('ai:models')
            ->setDescription('Show or download the pinned AI model files')
            ->addArgument('action', InputArgument::REQUIRED, 'status or fetch')
            ->addArgument('names', InputArgument::IS_ARRAY, 'Model names (default: all)')
            ->addOption('force', null, InputOption::VALUE_NONE, 'Download again even when the checksum matches');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int {
        $action = (string) $input->getArgument('action');
        /** @var list<string> $names */
        $names = (array) $input->getArgument('names');
        $names = $names === [] ? $this->store->names() : $names;

        foreach ($names as $name) {
            if (!$this->store->has($name)) {
                $output->writeln('<error>Unknown model: ' . $name . '</error>');

                return self::INVALID;
            }
        }

        if ($action === 'status') {
            $missing = 0;
            foreach ($this->store->status() as $name => $state) {
                if (!in_array($name, $names, true)) {
                    continue;
                }
                $missing += $state['available'] ? 0 : 1;
                $output->writeln($name . ': ' . ($state['available'] ? 'ok (' . $state['size'] . ' bytes)' : 'missing') . ' | ' . $state['path']);
            }

            return $missing === 0 ? self::SUCCESS : self::FAILURE;
        }

        if ($action !== 'fetch') {
            $output->writeln('<error>Action must be status or fetch.</error>');

            return self::INVALID;
        }

        $failed = 0;
        foreach ($names as $name) {
            try {
                $output->writeln($name . ': ' . ($this->store->fetch($name, (bool) $input->getOption('force')) ? 'downloaded' : 'already verified'));
            } catch (Throwable $e) {
                $failed++;
                $output->writeln('<error>' . $name . ': ' . $e->getMessage() . '</error>');
            }
        }

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
