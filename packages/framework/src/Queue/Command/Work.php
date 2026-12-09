<?php

declare(strict_types=1);

namespace Mammu\Queue\Command;

use InvalidArgumentException;
use Mammu\Queue\Config;
use Mammu\Queue\Worker;
use Mammu\Runtime\ResettableInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Command\SignalableCommandInterface;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

final class Work extends Command implements SignalableCommandInterface, ResettableInterface {
    private ?Worker $worker = null;
    private bool $stop = false;

    public function __construct(private readonly CommandContext $context) {
        parent::__construct('queue:work');
    }

    protected function configure(): void {
        $this->setDescription('Process durable jobs in isolated CLI subprocesses')
            ->addOption('queue', null, InputOption::VALUE_REQUIRED, 'Queue name', 'default')
            ->addOption('max-jobs', null, InputOption::VALUE_REQUIRED, 'Maximum attempts', '100')
            ->addOption('max-seconds', null, InputOption::VALUE_REQUIRED, 'Total time including the active job', '3600')
            ->addOption('memory', null, InputOption::VALUE_REQUIRED, 'Memory limit in MiB per process', '128')
            ->addOption('stop-when-empty', null, InputOption::VALUE_NONE, 'Stop when no job is available');
    }

    /** @return list<int> */
    public function getSubscribedSignals(): array {
        return extension_loaded('pcntl') ? [SIGINT, SIGTERM] : [];
    }

    public function handleSignal(int $signal, int|false $previousExitCode = 0): int|false {
        $this->stop = true;
        $this->worker?->stop();
        return false;
    }

    protected function execute(InputInterface $input, OutputInterface $output): int {
        $queue = CommandOptions::required($input, 'queue');
        Config::queueName($queue);
        $maxJobs = CommandOptions::number($input, 'max-jobs', 1, 1000000);
        $maxSeconds = CommandOptions::number($input, 'max-seconds', 1, 86400);
        $memory = CommandOptions::number($input, 'memory', 16, 1048576);
        $config = $this->context->durableConfig();
        $bootstrap = $config['workerBootstrap'] ?? null;
        if (!is_string($bootstrap) || !str_starts_with($bootstrap, '/') || !is_file($bootstrap) || !is_readable($bootstrap)) {
            throw new InvalidArgumentException('Configure workerBootstrap as a trusted readable absolute PHP file.');
        }
        $this->worker = new Worker($this->context->store(), $bootstrap, $config);
        try {
            if ($this->stop) {
                $this->worker->stop();
            }
            $count = $this->worker->run($queue, $maxJobs, $maxSeconds, $memory, (bool) $input->getOption('stop-when-empty'));
            $output->writeln('Attempts processed: ' . $count);
            return self::SUCCESS;
        } finally {
            $this->worker = null;
        }
    }

    public function reset(): void {
        $this->worker?->stop();
        $this->worker = null;
        $this->stop = false;
    }
}
