<?php

declare(strict_types=1);

namespace Mammu\Queue;

use InvalidArgumentException;
use LogicException;
use RuntimeException;

/**
 * CLI supervisor; each attempt runs in a fresh PHP process, including FFI.
 */
final class Worker {
    private bool $stop = false;

    /**
     * @param array<string, mixed> $config
     */
    public function __construct(
        private readonly Store $store,
        private readonly string $bootstrap,
        private readonly array $config = ['enabled' => true, 'driver' => 'mysql'],
    ) {
        // ZTS is accepted: the worker is a single-threaded CLI process and each job runs in its own subprocess, so
        // the thread-safe build changes nothing (FrankenPHP images ship ZTS only). pcntl is optional (signals).
        if (PHP_SAPI !== 'cli' || PHP_OS_FAMILY === 'Windows' || !function_exists('proc_open')) {
            throw new RuntimeException('Worker requires PHP CLI on Linux/macOS with proc_open.');
        }
        if (!is_file($bootstrap) || !str_starts_with($bootstrap, '/')) {
            throw new InvalidArgumentException('workerBootstrap must be a trusted absolute PHP file path.');
        }
    }

    public function stop(): void {
        $this->stop = true;
    }

    public function run(
        string $queue = 'default',
        int $maxJobs = 100,
        int $maxSeconds = 3600,
        int $memoryMb = 128,
        bool $stopWhenEmpty = false,
    ): int {
        Config::queueName($queue);
        if (
            $maxJobs < 1
            || $maxJobs > 1000000
            || $maxSeconds < 1
            || $maxSeconds > 86400
            || $memoryMb < 16
            || $memoryMb > 1048576
        ) {
            throw new InvalidArgumentException('Invalid worker limits.');
        }

        $config = Config::fromArray($this->config);
        if ($config['driver'] === 'sync') {
            throw new LogicException('queue:work requires mysql or redis driver.');
        }

        /** @var int $leaseSeconds */
        $leaseSeconds = $config['leaseSeconds'];
        /** @var int $backoffSeconds */
        $backoffSeconds = $config['backoffSeconds'];

        $worker = $this->store->startWorker($queue);
        $started = hrtime(true);
        $count = 0;

        try {
            while (
                !$this->stop
                && $count < $maxJobs
                && (hrtime(true) - $started) / 1e9 < $maxSeconds
                && memory_get_usage(true) < $memoryMb * 1048576
            ) {
                $this->store->touchWorker($worker);
                $job = $this->store->reserve($queue, $worker, $leaseSeconds);
                if ($job === null) {
                    if ($stopWhenEmpty) {
                        break;
                    }
                    usleep(200000);
                    continue;
                }

                $remaining = max(0.001, $maxSeconds - (hrtime(true) - $started) / 1e9);
                [$outcome, $reason, $retire] = $this->execute(
                    $job,
                    $leaseSeconds,
                    min((int) $job['timeout_seconds'], $remaining),
                    $memoryMb,
                );
                if ($reason !== 'ownership_lost') {
                    $this->store->finish($job, $outcome, $reason, $backoffSeconds);
                }
                $count++;
                $this->store->touchWorker($worker, true);
                if ($retire) {
                    throw new RuntimeException('Child cleanup failure; worker must be restarted.');
                }
            }
        } finally {
            $this->store->stopWorker($worker);
        }

        return $count;
    }

    /**
     * @param array<string, mixed> $job
     *
     * @return array{0: string, 1: string, 2: bool}
     */
    private function execute(array $job, int $leaseSeconds, float $timeout, int $memoryMb): array {
        $process = proc_open(
            [PHP_BINARY, '-d', 'memory_limit=' . $memoryMb . 'M', __DIR__ . '/job-process.php', $this->bootstrap],
            [0 => ['pipe', 'r'], 1 => ['file', '/dev/null', 'a'], 2 => ['file', '/dev/null', 'a'], 3 => ['pipe', 'w']],
            $pipes,
        );
        if (!is_resource($process)) {
            return ['failure', 'process_exit', false];
        }

        $start = hrtime(true);
        $heartbeat = $start;
        $result = '';
        $reason = null;
        $exit = null;

        try {
            fwrite($pipes[0], json_encode(['id' => $job['id'], 'token' => $job['token']], JSON_THROW_ON_ERROR));
            fclose($pipes[0]);
            stream_set_blocking($pipes[3], false);

            while (true) {
                $chunk = stream_get_contents($pipes[3], max(1, 256 - strlen($result)));
                if (is_string($chunk)) {
                    $result .= $chunk;
                }
                if (strlen($result) >= 256) {
                    $reason = 'process_exit';
                    break;
                }

                $status = proc_get_status($process);
                if (!$status['running']) {
                    $exit = $status['exitcode'];
                    break;
                }

                $now = hrtime(true);
                if ($this->stop) {
                    $reason = 'shutdown';
                    break;
                }
                if (($now - $start) / 1e9 >= $timeout) {
                    $reason = 'timeout';
                    break;
                }
                if (($now - $heartbeat) / 1e9 >= min(1, $leaseSeconds / 3)) {
                    if (!$this->store->heartbeat($job, $leaseSeconds)) {
                        $reason = 'ownership_lost';
                        break;
                    }
                    if ($this->store->cancellationRequested($job)) {
                        $reason = 'cancelled';
                        break;
                    }
                    $this->store->touchWorker((string) $job['worker_id']);
                    $heartbeat = $now;
                }
                usleep(20000);
            }
        } finally {
            // Even on DB error, never leave orphan FFI in the direct child.
            $status = proc_get_status($process);
            if ($status['running']) {
                proc_terminate($process, 15);
                $deadline = hrtime(true) + 200000000;
                do {
                    usleep(10000);
                    $status = proc_get_status($process);
                } while ($status['running'] && hrtime(true) < $deadline);
                if ($status['running']) {
                    proc_terminate($process, 9);
                }
            }
            if (is_resource($pipes[3])) {
                $tail = stream_get_contents($pipes[3], max(1, 256 - strlen($result)));
                if (is_string($tail)) {
                    $result .= $tail;
                }
                fclose($pipes[3]);
            }
            if (is_resource($pipes[0])) {
                fclose($pipes[0]);
            }
            proc_close($process);
        }

        if ($reason !== null) {
            return [$reason === 'cancelled' ? 'cancelled' : 'failure', $reason, false];
        }
        if ($exit !== 0) {
            return ['failure', 'process_exit', false];
        }

        return match ($result) {
            'success' => ['success', 'completed', false],
            'invalid_job' => ['failure', 'invalid_job', false],
            'cancelled' => ['cancelled', 'cancelled', false],
            'handler_error' => ['failure', 'handler_error', false],
            'cleanup_error' => ['failure', 'handler_error', true],
            default => ['failure', 'process_exit', false],
        };
    }
}
