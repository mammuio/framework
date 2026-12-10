<?php

declare(strict_types=1);

use Mammu\Foundation\ConfigRepository;
use Mammu\Monitor\Config as MonitorConfig;
use Mammu\Monitor\Monitor;
use Mammu\Queue\Config;
use Mammu\Queue\JobCancelled;
use Mammu\Queue\JobContext;
use Mammu\Queue\Payload;
use Mammu\Queue\Stores;
use Mammu\Runtime\Execution;

// Internal entry point; bootstrap is chosen by trusted code/config, never by the job.
if (PHP_SAPI !== 'cli' || !isset($argv[1])) {
    exit(1);
}

$result = fopen('php://fd/3', 'w');
if ($result === false) {
    exit(1);
}

$monitor = null;

try {
    $loaded = require $argv[1];
    $repository = $loaded instanceof ConfigRepository ? $loaded : new ConfigRepository(is_array($loaded) ? $loaded : []);
    $config = Config::fromRepository($repository);
    if ($config['driver'] === 'sync') {
        throw new LogicException('Invalid driver.');
    }

    $rawInput = stream_get_contents(STDIN, 512);
    /** @var array{id: string, token: string} $input */
    $input = json_decode($rawInput !== false ? $rawInput : '', true, 8, JSON_THROW_ON_ERROR);
    $store = Stores::fromRepository($repository);
    $row = $store->job($input['id']);

    /** @var int $leaseSeconds */
    $leaseSeconds = $config['leaseSeconds'];
    /** @var int $maxPayloadBytes */
    $maxPayloadBytes = $config['maxPayloadBytes'];

    if (
        $row === null
        || $row['state'] !== 'reserved'
        || !hash_equals((string) $row['token'], $input['token'])
        || !$store->heartbeat($row, $leaseSeconds)
        || $store->cancellationRequested($row)
    ) {
        exit(1);
    }

    $registry = Config::registryFromRepository($repository);
    $job = $registry->get((string) $row['name'], (int) $row['version']);
    /** @var array<string, mixed> $decodedPayload */
    $decodedPayload = json_decode((string) $row['payload'], true, 64, JSON_THROW_ON_ERROR);
    $payload = Payload::copy($decodedPayload, $maxPayloadBytes);

    // The attempt is identified by the reservation; history provides the execution_id.
    $context = new JobContext(
        (string) $row['name'],
        (int) $row['version'],
        (string) $row['queue'],
        (int) $row['priority'],
        is_string($row['correlation_id'] ?? null) ? $row['correlation_id'] : null,
        is_string($row['parent_execution_id'] ?? null) ? $row['parent_execution_id'] : null,
        is_string($row['origin_request_id'] ?? null) ? $row['origin_request_id'] : null,
        (string) $row['id'],
        $store->executionId($row),
        (int) $row['attempt'],
        static fn (): bool => $store->cancellationRequested($row),
    );
} catch (Throwable) {
    fwrite($result, 'invalid_job');
    exit(0);
}

/** @var ?Throwable $handlerFailure */
$handlerFailure = null;
/** @var ?Throwable $failure */
$failure = null;

try {
    // Without the connections the Monitor cannot find its database and silently records nothing.
    $dbConfigs = $repository->get('db', []);
    $environment = $repository->get('environment');
    $monitor = new Monitor(
        MonitorConfig::fromRepository($repository),
        is_array($dbConfigs) ? $dbConfigs : [],
        environment: is_string($environment) && $environment !== '' ? $environment : null,
    );
    $monitor->bootJob($context);
} catch (Throwable) {
    // Best effort.
}

try {
    (new Execution())->run(static function () use ($job, $payload, $context, &$handlerFailure): void {
        try {
            $job->validate($payload);
            $job->handle($payload, $context);
        } catch (Throwable $e) {
            $handlerFailure = $e;
            throw $e;
        }
    });
    fwrite($result, 'success');
} catch (Throwable $e) {
    $failure = $e;
    fwrite(
        $result,
        $e !== $handlerFailure
            ? 'cleanup_error'
            : ($e instanceof JobCancelled ? 'cancelled' : 'handler_error'),
    );
} finally {
    if ($monitor !== null) {
        if ($failure instanceof JobCancelled && $failure === $handlerFailure) {
            $monitor->executionCancelled();
            $monitor->finishExecution(null);
        } else {
            $monitor->finishExecution($failure === null ? 0 : null, $failure);
        }
    }
}

fclose($result);
