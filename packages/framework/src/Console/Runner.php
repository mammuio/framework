<?php

declare(strict_types=1);

namespace Mammu\Console;

use InvalidArgumentException;
use LogicException;
use Mammu\Foundation\ConfigRepository;
use Mammu\Module\Registry;
use Mammu\Monitor\Command\MonitorInstall;
use Mammu\Monitor\Command\MonitorMaintain;
use Mammu\Monitor\Command\MonitorPrune;
use Mammu\Monitor\Command\MonitorRollup;
use Mammu\Monitor\Command\MonitorStatus;
use Mammu\Monitor\Config;
use Mammu\Monitor\Monitor;
use Mammu\Queue\Command\CommandContext;
use Mammu\Queue\Command\Manifest;
use Mammu\Queue\Command\OutboxControlCommand;
use Mammu\Queue\Command\OutboxInstall;
use Mammu\Queue\Command\Relay;
use Mammu\Queue\Command\Status;
use Mammu\Queue\Command\Work;
use Mammu\Queue\Config as QueueConfig;
use Mammu\Runtime\Execution;
use Mammu\Runtime\ResettableInterface;
use Mammu\Scheduler\Command\SchedulerCommand;
use Mammu\Scheduler\Config as SchedulerConfig;
use Mammu\Scheduler\Scheduler;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\ArgvInput;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\ConsoleOutput;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

/** Worker-scoped console; one isolated Execution per invocation. */
final class Runner {
    private readonly Execution $execution;
    private bool $usable = true;

    public function __construct(
        private readonly Application $application,
        private readonly ?Monitor $monitor = null,
    ) {
        $this->execution = new Execution();
        $application->setAutoExit(false);
        $application->setCatchExceptions(false);
        $application->setCatchErrors(false);
    }

    public static function fromConfig(ConfigRepository $repository, ?Monitor $monitor = null): self {
        $config = Config::fromRepository($repository);
        $dbConfigs = $repository->get('db', []);
        if (!is_array($dbConfigs)) {
            throw new InvalidArgumentException('db must be an array.');
        }
        $environment = $repository->get('environment');
        $runner = new self(new Application('Mammu', '0.0.0-dev'), $monitor ?? new Monitor(
            $config,
            $dbConfigs,
            environment: is_string($environment) && $environment !== '' ? $environment : null,
        ));
        $registry = Registry::defaults($repository);
        $runner->register(new Doctor($config));
        $runner->register(new ModuleList($registry));
        $runner->register(new ModuleInstall($registry));
        $runner->register(new StartCommand($repository));
        foreach ([MonitorInstall::class, MonitorStatus::class, MonitorPrune::class,
            MonitorRollup::class, MonitorMaintain::class] as $commandClass) {
            $runner->register(new $commandClass($config, $dbConfigs));
        }

        $queueContext = new CommandContext($repository);
        foreach ([Status::class, Work::class, Relay::class, Manifest::class,
            OutboxInstall::class, OutboxControlCommand::class] as $commandClass) {
            $runner->register(new $commandClass($queueContext));
        }

        foreach (['list', 'run', 'work'] as $action) {
            $runner->register(new SchedulerCommand($action, static fn (): Scheduler => new Scheduler(
                config: SchedulerConfig::fromRepository($repository),
                queueConfig: QueueConfig::fromRepository($repository, false),
                jobRegistry: $action === 'list' ? null : QueueConfig::registryFromRepository($repository),
                dbConfigs: $dbConfigs,
            )));
        }

        $commands = $repository->get('settings.console.commands', []);
        if (!is_array($commands) || !array_is_list($commands)) {
            throw new InvalidArgumentException('settings.console.commands must be a list.');
        }
        foreach ($commands as $command) {
            if (is_string($command) && is_subclass_of($command, Command::class)) {
                $command = new $command();
            }
            if (!$command instanceof Command) {
                throw new InvalidArgumentException('Console commands must be Symfony Command instances or classes.');
            }
            $runner->register($command);
        }

        return $runner;
    }

    public function register(Command $command): void {
        $name = $command->getName();
        if ($name === null || $name === '') {
            throw new InvalidArgumentException('Command requires an explicit name.');
        }
        $candidates = array_merge([$name], $command->getAliases());
        if (count($candidates) !== count(array_unique($candidates))) {
            throw new InvalidArgumentException('Command names and aliases must be unique.');
        }
        foreach ($candidates as $candidate) {
            if ($this->application->has($candidate)) {
                throw new InvalidArgumentException('Command or alias already registered: ' . $candidate);
            }
        }
        $this->application->addCommands([$command]);
        if ($command instanceof ResettableInterface) {
            $this->registerResettable($command);
        }
    }

    public function registerResettable(ResettableInterface $service): void {
        $this->execution->registerResettable($service);
    }

    public function run(
        ?InputInterface $input = null,
        ?OutputInterface $output = null,
        ?string $correlationId = null,
        ?string $parentExecutionId = null,
        ?string $originRequestId = null,
    ): int {
        if (!$this->usable) {
            throw new LogicException('Console cannot be reused after execution cleanup failure.');
        }
        $input ??= new ArgvInput();
        $output ??= new ConsoleOutput();
        $scope = false;
        $code = null;
        $failure = null;
        try {
            return $code = $this->execution->run(function () use (
                $input,
                $output,
                $correlationId,
                $parentExecutionId,
                $originRequestId,
                &$scope,
                &$failure,
            ): int {
                try {
                    $name = $input->getFirstArgument();
                    if ($name !== null) {
                        // Resolve aliases before deciding whether a command is operational.
                        $name = $this->application->find($name)->getName();
                        if ($name !== null && $this->shouldMonitor($name)
                            && !$input->hasParameterOption(['--help', '-h'], true)) {
                            $this->monitor?->bootExecution($name, $correlationId, $parentExecutionId, $originRequestId);
                            $scope = $this->monitor !== null;
                        }
                    }
                    return $this->application->run($input, $output);
                } catch (Throwable $exception) {
                    $failure = $exception;
                    // Driver and application exception messages may contain secrets.
                    $output->writeln('<error>Command failed (' . $exception::class . ').</error>');
                    return Command::FAILURE;
                }
            });
        } catch (Throwable $exception) {
            $this->usable = false;
            $failure = $exception;
            throw $exception;
        } finally {
            if ($scope) {
                $this->monitor?->finishExecution($code, $failure);
            }
        }
    }

    private function shouldMonitor(string $name): bool {
        if (in_array($name, ['help', 'list', 'doctor', 'start'], true)) {
            return false;
        }
        foreach (['monitor:', 'module:', 'queue:', 'scheduler:'] as $prefix) {
            if (str_starts_with($name, $prefix)) {
                return false;
            }
        }
        return true;
    }
}
