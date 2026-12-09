<?php

declare(strict_types=1);

namespace Mammu\Console;

use InvalidArgumentException;
use Mammu\Foundation\ConfigRepository;
use Mammu\Runtime\ResettableInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Supervises enabled background services (queue worker, outbox relay, scheduler).
 */
final class StartCommand extends Command implements ResettableInterface {
    private bool $stopping = false;

    public function __construct(
        private readonly ConfigRepository $repository,
        private readonly ?string $frameworkBin = null,
    ) {
        parent::__construct('start');
    }

    public function reset(): void {
        $this->stopping = false;
    }

    protected function configure(): void {
        $this
            ->setDescription('Start and supervise enabled background services.')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'List enabled services without starting subprocesses.')
            ->addOption('no-queue', null, InputOption::VALUE_NONE, 'Skip queue:work even if queue is enabled.')
            ->addOption('no-relay', null, InputOption::VALUE_NONE, 'Skip queue:outbox:relay even if outbox is enabled.')
            ->addOption('no-scheduler', null, InputOption::VALUE_NONE, 'Skip scheduler:work even if scheduler is enabled.')
            ->addOption('poll-interval', null, InputOption::VALUE_REQUIRED, 'Supervisor poll interval in milliseconds (100-10000).', '1000');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int {
        $pollInterval = $this->parsePollInterval($input->getOption('poll-interval'));
        $services = $this->resolveEnabledServices($input);

        if ($services === []) {
            $output->writeln('<info>No background services are enabled.</info>');

            return self::SUCCESS;
        }

        if ((bool) $input->getOption('dry-run')) {
            $output->writeln('<info>Enabled services (dry-run):</info>');
            foreach ($services as $name => $command) {
                $output->writeln('  - ' . $name . ': ' . implode(' ', $command));
            }

            return self::SUCCESS;
        }

        return $this->supervise($services, $pollInterval, $output);
    }

    /**
     * @return array<string, list<string>>
     */
    public function resolveEnabledServices(InputInterface $input): array {
        $bin = $this->frameworkBin ?? dirname(__DIR__, 4) . '/bin/framework';
        $services = [];

        $queueEnabled = (bool) $this->repository->get('queue.enabled', false);
        $queueDriver = (string) $this->repository->get('queue.driver', 'sync');
        $outboxEnabled = (bool) $this->repository->get('queue.outbox.enabled', false);
        $schedulerEnabled = (bool) $this->repository->get('scheduler.enabled', false);

        if ($queueEnabled && $queueDriver !== 'sync' && !(bool) $input->getOption('no-queue')) {
            $services['queue:work'] = [PHP_BINARY, $bin, 'queue:work'];
        }

        if ($queueEnabled && $outboxEnabled && !(bool) $input->getOption('no-relay')) {
            $services['queue:outbox:relay'] = [PHP_BINARY, $bin, 'queue:outbox:relay'];
        }

        if ($schedulerEnabled && !(bool) $input->getOption('no-scheduler')) {
            $services['scheduler:work'] = [PHP_BINARY, $bin, 'scheduler:work'];
        }

        return $services;
    }

    private function parsePollInterval(mixed $value): int {
        if (!is_string($value) && !is_int($value)) {
            throw new InvalidArgumentException('poll-interval must be an integer between 100 and 10000.');
        }

        $parsed = filter_var($value, FILTER_VALIDATE_INT);
        if ($parsed === false || $parsed < 100 || $parsed > 10000) {
            throw new InvalidArgumentException('poll-interval must be an integer between 100 and 10000.');
        }

        return $parsed;
    }

    /**
     * @param array<string, list<string>> $services
     */
    private function supervise(array $services, int $pollIntervalMs, OutputInterface $output): int {
        $this->registerSignalHandlers();
        $processes = [];

        try {
            foreach ($services as $name => $command) {
                $descriptors = [
                    0 => ['file', 'php://stdin', 'r'],
                    1 => ['file', 'php://stdout', 'w'],
                    2 => ['file', 'php://stderr', 'w'],
                ];
                $process = proc_open($command, $descriptors, $pipes);
                if (!is_resource($process)) {
                    $output->writeln("<error>Failed to start service: {$name}</error>");

                    return self::FAILURE;
                }
                $processes[$name] = $process;
                $output->writeln("<info>Started service: {$name}</info>");
            }

            while (!$this->stopping && $processes !== []) {
                foreach ($processes as $name => $process) {
                    $status = proc_get_status($process);
                    if (!$status['running']) {
                        proc_close($process);
                        unset($processes[$name]);
                        $exitCode = $status['exitcode'];
                        $output->writeln("<comment>Service {$name} exited with code {$exitCode}.</comment>");
                        if ($exitCode !== 0) {
                            $this->stopping = true;

                            return self::FAILURE;
                        }
                    }
                }

                if ($processes !== []) {
                    usleep($pollIntervalMs * 1000);
                }
            }

            return self::SUCCESS;
        } finally {
            foreach ($processes as $name => $process) {
                $status = proc_get_status($process);
                if ($status['running']) {
                    proc_terminate($process);
                }
                proc_close($process);
                $output->writeln("<info>Stopped service: {$name}</info>");
            }
        }
    }

    private function registerSignalHandlers(): void {
        if (!function_exists('pcntl_async_signals') || !function_exists('pcntl_signal')) {
            return;
        }

        pcntl_async_signals(true);
        $handler = function (): void {
            $this->stopping = true;
        };
        pcntl_signal(SIGINT, $handler);
        pcntl_signal(SIGTERM, $handler);
    }
}
