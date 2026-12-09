<?php

declare(strict_types=1);

namespace Mammu\Scheduler\Command;

use Closure;
use DateTimeImmutable;
use InvalidArgumentException;
use Mammu\Runtime\ResettableInterface;
use Mammu\Scheduler\Scheduler;
use Symfony\Component\Console\Command\{Command, SignalableCommandInterface};
use Symfony\Component\Console\Input\{InputInterface, InputOption};
use Symfony\Component\Console\Output\OutputInterface;

/** Plans and publishes occurrences; handlers run only through Queue. */
final class SchedulerCommand extends Command implements SignalableCommandInterface, ResettableInterface {
    private bool $stop = false;

    public function __construct(private readonly string $action, private readonly Closure $schedulerFactory) {
        if (!in_array($action, ['list', 'run', 'work'], true)) {
            throw new InvalidArgumentException('Invalid Scheduler action.');
        }
        parent::__construct('scheduler:' . $action);
    }

    protected function configure(): void {
        $this->setDescription('Plan tasks with durable occurrences and outbox delivery');
        if ($this->action === 'run') {
            $this->addOption('from', null, InputOption::VALUE_REQUIRED, 'Exclusive ISO 8601 start with offset')
                ->addOption('until', null, InputOption::VALUE_REQUIRED, 'Inclusive ISO 8601 end with offset')
                ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Show the plan without publishing');
        }
        if ($this->action === 'work') {
            $this->addOption('max-seconds', null, InputOption::VALUE_REQUIRED, 'Cooperative process deadline in seconds', '3600')
                ->addOption('poll-seconds', null, InputOption::VALUE_REQUIRED, 'Seconds between ticks', '1');
        }
    }

    /** @return list<int> */
    public function getSubscribedSignals(): array {
        return extension_loaded('pcntl') ? [SIGINT, SIGTERM] : [];
    }
    public function handleSignal(int $signal, int|false $previousExitCode = 0): int|false {
        $this->stop = true;
        return false;
    }

    protected function execute(InputInterface $input, OutputInterface $output): int {
        $from = $this->action === 'run' ? $this->date($input->getOption('from')) : null;
        $until = $this->action === 'run' ? $this->date($input->getOption('until')) : null;
        if ($from !== null && $until !== null && $from > $until) {
            throw new InvalidArgumentException('Start must not exceed end.');
        }
        $max = $this->action === 'work' ? $this->number($input->getOption('max-seconds'), 86400) : 1;
        $poll = $this->action === 'work' ? $this->number($input->getOption('poll-seconds'), 60) : 1;
        $scheduler = ($this->schedulerFactory)();
        if (!$scheduler instanceof Scheduler) {
            throw new InvalidArgumentException('Scheduler factory must return Scheduler.');
        }
        if ($this->action === 'list') {
            $this->write($output, $scheduler->describe());
            return self::SUCCESS;
        }
        if ($this->action === 'run') {
            $this->write($output, $input->getOption('dry-run') ? $scheduler->plan($from, $until) : $scheduler->run($from, $until));
            return self::SUCCESS;
        }
        $deadline = hrtime(true) + $max * 1e9;
        do {
            $until = $scheduler->now();
            $this->write($output, $scheduler->run(until: $until));
            // Short waits allow cooperative signal handling.
            $next = min($deadline, hrtime(true) + $poll * 1e9);
            while (!$this->stop && hrtime(true) < $next) {
                usleep(100000);
            }
        } while (!$this->stop && hrtime(true) < $deadline);
        return self::SUCCESS;
    }

    private function date(mixed $value): ?DateTimeImmutable {
        if ($value === null) {
            return null;
        }
        if (!is_string($value) || !preg_match('/\A\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d(?:Z|[+-]\d\d:\d\d)\z/', $value)) {
            throw new InvalidArgumentException('Date requires ISO 8601 with seconds and offset.');
        }
        $date = new DateTimeImmutable($value);
        $errors = DateTimeImmutable::getLastErrors();
        if ($errors !== false && ($errors['warning_count'] || $errors['error_count'])) {
            throw new InvalidArgumentException('Invalid date.');
        }
        return $date;
    }

    private function number(mixed $value, int $max): int {
        if (!is_string($value) || !ctype_digit($value) || strlen($value) > 6 || (int) $value < 1 || (int) $value > $max) {
            throw new InvalidArgumentException('Invalid limit.');
        }
        return (int) $value;
    }

    public function reset(): void {
        $this->stop = false;
    }

    /** @param array<int, array<string, mixed>> $rows */
    private function write(OutputInterface $output, array $rows): void {
        $output->writeln(json_encode($rows, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    }
}
