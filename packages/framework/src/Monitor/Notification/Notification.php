<?php

declare(strict_types=1);

namespace Mammu\Monitor\Notification;

use DateTimeImmutable;

/**
 * Immutable facts of a request that triggered an alert.
 *
 * The content already went through the same cleaning as the monitor (PDO
 * exception and fatal messages without values, never the full URL, query string
 * or request body).
 */
final class Notification {
    /** Possible reasons in `$reasons`. */
    public const REASONS = [
        'status',
        'exception',
        'fatal',
        'slowRequest',
        'slowQuery',
        'externalError',
        'slowExternal',
        'executionFailed',
        'executionCancelled',
        'slowCommand',
        'slowJob',
    ];

    /**
     * @param list<string> $reasons        reasons (see REASONS) why the request is notable
     * @param list<array{class: string, message: string, file: string, line: int, traceHash: string, fatal: bool}> $exceptions
     * @param list<array{kind: string, target: string, status: ?int, durationMs: float}> $externalErrors
     * @param string       $fingerprint    groups equal occurrences (traceHash of the first exception, or route + status)
     * @param int          $suppressed     equal alerts swallowed by the throttle since the last one sent
     */
    public function __construct(
        public readonly array $reasons,
        public readonly string $requestId,
        public readonly string $route,
        public readonly string $method,
        public readonly int $status,
        public readonly float $durationMs,
        public readonly string $env,
        public readonly ?string $release,
        public readonly ?string $userId,
        public readonly array $exceptions,
        public readonly array $externalErrors,
        public readonly string $fingerprint,
        public readonly DateTimeImmutable $occurredAt,
        public readonly int $suppressed = 0,
        public readonly string $executionKind = 'http',
        public readonly ?string $executionId = null,
        public readonly ?string $correlationId = null,
        public readonly ?string $command = null,
        public readonly ?string $outcome = null,
        public readonly ?int $exitCode = null,
        public readonly ?string $job = null,
    ) {
    }

    /** Copy with the suppressed-alert counter (filled by the Dispatcher). */
    public function withSuppressed(int $suppressed): self {
        return new self(
            $this->reasons,
            $this->requestId,
            $this->route,
            $this->method,
            $this->status,
            $this->durationMs,
            $this->env,
            $this->release,
            $this->userId,
            $this->exceptions,
            $this->externalErrors,
            $this->fingerprint,
            $this->occurredAt,
            $suppressed,
            $this->executionKind,
            $this->executionId,
            $this->correlationId,
            $this->command,
            $this->outcome,
            $this->exitCode,
            $this->job,
        );
    }

    /** Short title, e.g. `[prd] 500 GET /v1/users/{id:int} — PDOException`. */
    public function title(): string {
        if ($this->executionKind !== 'http') {
            $subject = $this->executionKind === 'job' ? $this->job : $this->command;

            return '[' . $this->env . '] ' . $subject . ' — ' . $this->outcome
                . ($this->exitCode !== null ? ' (exit ' . $this->exitCode . ')' : '');
        }

        $head = '[' . $this->env . '] ' . $this->status . ' ' . $this->method . ' ' . $this->route;
        $first = $this->exceptions[0]['class'] ?? null;

        return $first !== null ? $head . ' — ' . $first : $head;
    }

    /** Multiline text ready for chat/e-mail (no HTML). */
    public function text(): string {
        $lines = [$this->title()];

        $first = $this->exceptions[0] ?? null;

        if ($first !== null) {
            if ($first['message'] !== '') {
                $lines[] = $first['message'];
            }

            $lines[] = $first['file'] . ':' . $first['line'];
        }

        $lines[] = ($this->executionKind === 'http'
                ? 'Request: ' . $this->requestId
                : 'Execution: ' . $this->executionId . ' · correlation ' . $this->correlationId)
            . ' · ' . round($this->durationMs) . ' ms'
            . ($this->userId !== null ? ' · user ' . $this->userId : '')
            . ($this->release !== null ? ' · release ' . $this->release : '');
        $lines[] = 'Reasons: ' . implode(', ', $this->reasons);

        foreach ($this->externalErrors as $call) {
            $lines[] = 'External: ' . $call['kind'] . ':' . $call['target'] . ' → ' . ($call['status'] ?? 'failure');
        }

        if (count($this->exceptions) > 1) {
            $lines[] = '+' . (count($this->exceptions) - 1)
                . ($this->executionKind === 'http'
                    ? ' exception(s) in the same request'
                    : ' exception(s) in the same execution');
        }

        if ($this->suppressed > 0) {
            $lines[] = $this->suppressed . ' equal alert(s) suppressed since the last one';
        }

        return implode("\n", $lines);
    }

    /**
     * @return array<string, mixed> JSON/array payload (camelCase keys)
     */
    public function toArray(): array {
        $payload = [
            'title' => $this->title(),
            'reasons' => $this->reasons,
            'requestId' => $this->requestId,
            'route' => $this->route,
            'method' => $this->method,
            'status' => $this->status,
            'durationMs' => round($this->durationMs, 2),
            'env' => $this->env,
            'release' => $this->release,
            'userId' => $this->userId,
            'exceptions' => $this->exceptions,
            'externalErrors' => $this->externalErrors,
            'fingerprint' => $this->fingerprint,
            'occurredAt' => $this->occurredAt->format(DATE_ATOM),
            'suppressed' => $this->suppressed,
        ];

        if ($this->executionKind !== 'http') {
            foreach (['requestId', 'route', 'method', 'status', 'userId'] as $key) {
                unset($payload[$key]);
            }

            $payload += [
                'executionKind' => $this->executionKind,
                'executionId' => $this->executionId,
                'correlationId' => $this->correlationId,
                'command' => $this->command,
                'outcome' => $this->outcome,
                'exitCode' => $this->exitCode,
            ];
        }

        if ($this->executionKind === 'job') {
            unset($payload['command'], $payload['exitCode']);
            $payload['job'] = $this->job;
        }

        return $payload;
    }
}
