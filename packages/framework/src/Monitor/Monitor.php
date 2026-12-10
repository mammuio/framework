<?php

declare(strict_types=1);

namespace Mammu\Monitor;

use Closure;
use DateTimeImmutable;
use InvalidArgumentException;
use LogicException;
use Mammu\Monitor\Notification\Dispatcher;
use Mammu\Monitor\Notification\Notification;
use Mammu\Monitor\Sinks\DatabaseSink;
use Mammu\Monitor\Sinks\SinkInterface;
use Mammu\Queue\JobContext;
use Mammu\Runtime\ResettableInterface;
use Throwable;

/**
 * Monitor facade for one HTTP request or one execution scope.
 *
 * The instance is request-scoped: `boot()` starts an HTTP scope, `flush()`
 * writes the sampled batch and clears the scope, and `reset()` clears every
 * injected dependency. Execution scopes (`bootExecution()` /
 * `finishExecution()`) are explicit and never infer outcomes from exit codes.
 */
final class Monitor implements ResettableInterface {
    private const ROUTE_MAX = 191;
    private const USER_MAX = 64;
    private const METHOD_MAX = 10;
    private const ENV_MAX = 20;
    private const RELEASE_MAX = 64;
    private const TARGET_MAX = 191;
    private const DURATION_MAX_MS = 99999999.99;
    private const INVALID_TARGET = '(invalid)';
    private const UNMATCHED = '(unmatched)';

    /** @var list<string> */
    private const EXTERNAL_KINDS = ['http', 'mail', 'storage', 'listener', 'cache'];

    private const FATAL_TYPES = E_ERROR | E_PARSE | E_CORE_ERROR | E_COMPILE_ERROR | E_USER_ERROR | E_RECOVERABLE_ERROR;

    private bool $nonHttp = false;
    /** @var array<string, mixed>|null */
    private ?array $execution = null;
    private ?int $executionStart = null;
    private bool $cancelled = false;
    private bool $finalizingExecution = false;
    private bool $booted = false;
    private bool $flushed = false;
    private bool $ignored = false;
    private bool $responseFinished = false;

    private ?string $requestId = null;
    private ?float $start = null;
    private ?string $bootMethod = null;

    /** @var array<string, mixed> */
    private array $context = [];

    private ?SinkInterface $sink = null;
    private bool $sinkInjected = false;
    private string $executionKind = 'command';
    private ?CircuitBreaker $breaker = null;
    private ?CircuitBreaker $executionBreaker = null;

    private ?Buffer $buffer = null;
    /** @var array<int, true> */
    private array $seenExceptions = [];

    private readonly Sampler $sampler;

    private ?Dispatcher $notifier = null;

    /**
     * @param array<string, mixed> $dbConfigs Database configurations used by the default sink.
     */
    public function __construct(
        private readonly Config $config,
        private readonly array $dbConfigs = [],
        ?SinkInterface $sink = null,
        ?CircuitBreaker $breaker = null,
        ?CircuitBreaker $executionBreaker = null,
        private readonly ?Closure $idGenerator = null,
        private readonly ?Closure $fatalProvider = null,
        private readonly ?Closure $finisher = null,
        private readonly ?string $environment = null,
        ?Dispatcher $notifier = null,
    ) {
        if ($sink !== null) {
            $this->sink = $sink;
            $this->sinkInjected = true;
        }

        $this->breaker = $breaker;
        $this->executionBreaker = $executionBreaker ?? $breaker;
        $this->sampler = new Sampler($config);
        $this->notifier = $notifier;
    }

    /**
     * Initializes the HTTP scope for the current request (idempotent).
     */
    public function boot(?string $method = null): void {
        try {
            if ($this->booted || !$this->enabled()) {
                return;
            }

            $this->booted = true;
            $this->flushed = false;
            $this->responseFinished = false;
            $this->bootMethod = self::stringOr($method ?? ($_SERVER['REQUEST_METHOD'] ?? null), 'GET');
            $this->start = is_numeric($_SERVER['REQUEST_TIME_FLOAT'] ?? null)
                ? (float) $_SERVER['REQUEST_TIME_FLOAT']
                : microtime(true);
            $this->requestId = $this->resolveRequestId(
                is_string($_SERVER['HTTP_X_REQUEST_ID'] ?? null) ? $_SERVER['HTTP_X_REQUEST_ID'] : null,
            );

            $this->ignored = strtoupper($this->bootMethod) === 'OPTIONS'
                && isset($_SERVER['HTTP_ACCESS_CONTROL_REQUEST_METHOD']);
        } catch (Throwable) {
            $this->resetRequest();
        }
    }

    /**
     * Opens a CLI execution scope with explicit correlation.
     */
    public function bootExecution(
        string $name,
        ?string $correlationId = null,
        ?string $parentExecutionId = null,
        ?string $originRequestId = null,
    ): ?string {
        return $this->startExecution($name, $correlationId, $parentExecutionId, $originRequestId);
    }

    /** Opens a job scope using the persisted attempt identity, without its payload. */
    public function bootJob(JobContext $context): ?string {
        return $this->startExecution(
            $context->name,
            $context->correlationId,
            $context->parentExecutionId,
            $context->originRequestId,
            'job',
            $context->executionId,
        );
    }

    private function startExecution(
        string $name,
        ?string $correlationId,
        ?string $parentExecutionId,
        ?string $originRequestId,
        string $kind = 'command',
        ?string $executionId = null,
    ): ?string {
        foreach (
            [
                [$correlationId, '/\A[A-Za-z0-9_-]{1,64}\z/'],
                [$parentExecutionId, '/\A[a-f0-9]{32}\z/'],
                [$originRequestId, '/\A[A-Za-z0-9-]{8,64}\z/'],
            ] as [$id, $pattern]
        ) {
            if ($id !== null && preg_match($pattern, $id) !== 1) {
                throw new InvalidArgumentException('Invalid correlation identifier.');
            }
        }

        if ($this->booted || $this->nonHttp) {
            throw new LogicException('Monitor already has an active scope.');
        }

        $this->resetRequest();
        $this->nonHttp = true;
        $this->executionKind = $kind;

        if (!$this->enabled()) {
            return null;
        }

        try {
            $id = $executionId ?? bin2hex(random_bytes(16));
            $this->execution = [
                'execution_id' => $id,
                'correlation_id' => $correlationId ?? $id,
                'parent_execution_id' => $parentExecutionId,
                'origin_request_id' => $originRequestId,
                'kind' => $kind,
                'name' => self::cut($name, self::ROUTE_MAX),
            ];
            $this->start = microtime(true);
            $this->executionStart = hrtime(true);

            return $id;
        } catch (Throwable) {
            return null;
        }
    }

    public function executionId(): ?string {
        $id = $this->execution['execution_id'] ?? null;

        return is_string($id) ? $id : null;
    }

    public function executionCancelled(): void {
        if ($this->execution !== null) {
            $this->cancelled = true;
        }
    }

    /**
     * Finalizes the execution scope after cleanup. Telemetry never changes the
     * command return code or its exception.
     */
    public function finishExecution(?int $exitCode, ?Throwable $failure = null, ?float $rand = null): void {
        try {
            if ($this->execution === null || !$this->enabled()) {
                return;
            }

            if ($failure !== null) {
                $this->exception($failure);
            }

            $outcome = $failure !== null
                ? 'failure'
                : ($this->cancelled ? 'cancelled' : ($exitCode === 0 ? 'success' : 'failure'));

            $this->execution['outcome'] = $outcome;
            $this->execution['exit_code'] = $this->executionKind === 'job' ? null : $exitCode;

            $start = $this->start ?? microtime(true);
            $durationMs = self::clampDuration(
                (hrtime(true) - ($this->executionStart ?? hrtime(true))) / 1e6,
            );
            $buffer = $this->buffer;

            $this->finalizingExecution = true;

            $this->notify(0, $durationMs, $buffer, $start);

            $notable = $outcome !== 'success'
                || ($buffer?->hasExceptions() ?? false)
                || $durationMs >= (float) $this->config->get($this->executionKind === 'job' ? 'slowMs.job' : 'slowMs.command')
                || ($buffer !== null && $buffer->maxQueryMs() >= (float) $this->config->get('slowMs.query'))
                || ($buffer !== null && $buffer->maxExternalMs() > 0
                    && $buffer->maxExternalMs() >= (float) $this->config->get('slowMs.external'));

            $weight = $notable ? 1.0 : $this->sampler->normalWeight($rand);

            if ($weight === null || $this->breaker()->isOpen()) {
                return;
            }

            $row = $this->execution + [
                'ts' => gmdate('Y-m-d H:i:s', (int) $start),
                'duration_ms' => round($durationMs, 2),
                'env' => $this->environmentName(),
                'app_release' => $this->release(),
                'dropped_events' => $buffer?->droppedEvents() ?? 0,
                'sample_weight' => $weight,
            ];
            $row['memory_kb'] = intdiv(memory_get_usage(true), 1024);

            $batch = ['executions' => [$row]];

            if ($buffer !== null) {
                $batch += [
                    'executionQueries' => $this->queryRows($buffer, $weight),
                    'executionExceptions' => $this->exceptionRows($buffer, $weight, $start),
                    'executionExternal' => $this->externalRows($buffer, $weight),
                ];
            }

            try {
                $this->sink()->write($batch);
                $this->breaker()->recordSuccess();
            } catch (Throwable $e) {
                $this->handleWriteFailure($this->breaker(), $e, $batch);
            }
        } catch (Throwable) {
            // Telemetry is best effort.
        } finally {
            $this->resetRequest();
        }
    }

    /** True when the matched route pattern is in `ignoreRoutes` (glob patterns, e.g. `system/monitor/*`). */
    private function routeIgnored(): bool {
        $patterns = $this->config->get('ignoreRoutes', []);
        $route = $this->context['route'] ?? null;

        if (!is_array($patterns) || !is_string($route)) {
            return false;
        }

        foreach ($patterns as $pattern) {
            if (is_string($pattern) && fnmatch($pattern, $route)) {
                return true;
            }
        }

        return false;
    }

    public function enabled(): bool {
        return $this->config->enabled() && (
            !$this->nonHttp
            || (
                $this->config->get($this->executionKind === 'job' ? 'jobs.enabled' : 'executions.enabled') === true
                && !$this->finalizingExecution
            )
        );
    }

    public function requestId(): ?string {
        return $this->enabled() ? $this->requestId : null;
    }

    /**
     * Uses an incoming id when safe; otherwise generates 16 random bytes in hex.
     */
    public function resolveRequestId(?string $incoming): string {
        if ($incoming !== null && preg_match('/\A[A-Za-z0-9-]{8,64}\z/', $incoming) === 1) {
            return $incoming;
        }

        return $this->idGenerator !== null
            ? (string) ($this->idGenerator)()
            : bin2hex(random_bytes(16));
    }

    /**
     * Response headers to be applied by the HTTP layer.
     *
     * @return array<string, string>
     */
    public function responseHeaders(): array {
        if (!$this->enabled() || !$this->config->get('exposeRequestId') || $this->requestId === null) {
            return [];
        }

        return ['X-Request-Id' => $this->requestId];
    }

    /**
     * Records the matched route pattern (never the real URL), method and version.
     */
    public function route(string $pattern, string $method, int $version): void {
        try {
            if (!$this->enabled()) {
                return;
            }

            $this->context['route'] = self::cut($pattern, self::ROUTE_MAX);
            $this->context['method'] = $method;
            $this->context['version'] = $version;
        } catch (Throwable) {
            // The monitor never breaks the application.
        }
    }

    public function user(mixed $auth): void {
        try {
            if (!$this->enabled()) {
                return;
            }

            $this->context['user_id'] = $this->extractUserId($auth);
        } catch (Throwable) {
            // The monitor never breaks the application.
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function snapshot(): array {
        if (!$this->enabled()) {
            return [];
        }

        return [
            'request_id' => $this->requestId,
            'route' => $this->context['route'] ?? null,
            'method' => $this->context['method'] ?? $this->bootMethod,
            'version' => $this->context['version'] ?? null,
            'user_id' => $this->context['user_id'] ?? null,
        ];
    }

    public function queryStart(): ?int {
        try {
            if (!$this->enabled()) {
                return null;
            }

            $now = hrtime(true);

            return is_int($now) ? $now : null;
        } catch (Throwable) {
            return null;
        }
    }

    public function queryEnd(?int $start, string $sql, string $connection = 'default'): void {
        try {
            if ($start === null || !$this->enabled()) {
                return;
            }

            $durationMs = self::clampDuration((hrtime(true) - $start) / 1e6);
            $this->buffer()->addQuery($sql, $durationMs, $connection, time());
        } catch (Throwable) {
            // The monitor never breaks the application.
        }
    }

    public function exception(Throwable $e): void {
        try {
            if (!$this->enabled()) {
                return;
            }

            $id = spl_object_id($e);

            if (isset($this->seenExceptions[$id])) {
                return;
            }

            if ($this->buffer()->addException(['throwable' => $e])) {
                $this->seenExceptions[$id] = true;
            }
        } catch (Throwable) {
            // The monitor never breaks the application.
        }
    }

    public function external(string $kind, string $target, float $durationMs, ?int $status = null): void {
        try {
            if (!$this->enabled()) {
                return;
            }

            $this->recordExternal($kind, $target, $durationMs, $status);
        } catch (Throwable) {
            // The monitor never breaks the application.
        }
    }

    public function externalStart(): ?int {
        try {
            if (!$this->enabled()) {
                return null;
            }

            $now = hrtime(true);

            return is_int($now) ? $now : null;
        } catch (Throwable) {
            return null;
        }
    }

    public function externalEnd(?int $start, string $kind, string $target, ?int $status = null): void {
        try {
            if ($start === null || !$this->enabled()) {
                return;
            }

            $this->recordExternal($kind, $target, max(0.0, (hrtime(true) - $start) / 1e6), $status);
        } catch (Throwable) {
            // The monitor never breaks the application.
        }
    }

    /**
     * Executes `$call` measured as an external call. Returns exactly what the
     * call returns and rethrows exactly what it throws (recorded with status
     * null). A normal return counts as 200 unless `$statusFrom` extracts a
     * different status.
     *
     * @param Closure(mixed): mixed|null $statusFrom
     */
    public function trackExternal(
        string $kind,
        string $target,
        Closure $call,
        ?Closure $statusFrom = null,
    ): mixed {
        $start = $this->externalStart();

        if ($start === null) {
            return $call();
        }

        try {
            $result = $call();
        } catch (Throwable $e) {
            $this->externalEnd($start, $kind, $target, null);

            throw $e;
        }

        $status = 200;

        if ($statusFrom !== null) {
            try {
                $status = self::toStatus($statusFrom($result));
            } catch (Throwable) {
                $status = null;
            }
        }

        $this->externalEnd($start, $kind, $target, $status);

        return $result;
    }

    /**
     * Raw request events for diagnostics and tests.
     *
     * @return array<string, mixed>
     */
    public function events(): array {
        if (!$this->enabled()) {
            return [];
        }

        return [
            'queries' => $this->buffer?->queries() ?? [],
            'exceptions' => $this->buffer?->exceptions() ?? [],
            'external' => $this->buffer?->externals() ?? [],
            'dropped' => $this->buffer?->droppedEvents() ?? 0,
        ];
    }

    /**
     * Closes the HTTP request: applies sampling and writes through the sink.
     * Never throws and always clears the request scope for worker safety.
     */
    public function flush(?int $status = null, ?float $rand = null): void {
        try {
            if ($this->nonHttp || !$this->booted || $this->flushed || !$this->enabled()) {
                return;
            }

            $this->flushed = true;

            if ($this->ignored || $this->routeIgnored()) {
                return;
            }

            $status ??= (int) (http_response_code() ?: 200);
            $start = $this->start ?? microtime(true);
            $durationMs = max(0.0, (microtime(true) - $start) * 1000);

            $fatal = $this->readFatal();

            if ($fatal !== null) {
                $this->buffer()->addFatal(['fatal' => $fatal]);
                $status = max($status, 500);
            }

            $buffer = $this->buffer;

            $this->notify($status, $durationMs, $buffer, $start);

            $weight = $this->sampler->weight(
                $status,
                $durationMs,
                $buffer !== null && $buffer->hasExceptions(),
                $buffer !== null ? $buffer->maxQueryMs() : 0.0,
                $rand,
                $buffer !== null ? $buffer->maxExternalMs() : 0.0,
            );

            if ($weight === null) {
                return;
            }

            $breaker = $this->breaker();

            if ($breaker->isOpen()) {
                return;
            }

            $this->finishResponse();

            $batch = ['requests' => [$this->requestRow($status, $durationMs, $weight, $start)]];

            if ($buffer !== null) {
                $queries = $this->queryRows($buffer, $weight);

                if ($queries !== []) {
                    $batch['queries'] = $queries;
                }

                $exceptions = $this->exceptionRows($buffer, $weight, $start);

                if ($exceptions !== []) {
                    $batch['exceptions'] = $exceptions;
                }

                $external = $this->externalRows($buffer, $weight);

                if ($external !== []) {
                    $batch['external'] = $external;
                }
            }

            try {
                $this->sink()->write($batch);
                $breaker->recordSuccess();
            } catch (Throwable $e) {
                $this->handleWriteFailure($breaker, $e, $batch);
            }
        } catch (Throwable) {
            // The monitor never breaks the application.
        } finally {
            $this->resetRequest();
        }
    }

    /**
     * Clears the current request/execution scope.
     */
    public function resetRequest(): void {
        $this->notifier?->reset();
        $this->nonHttp = false;
        $this->executionKind = 'command';
        $this->execution = null;
        $this->executionStart = null;
        $this->cancelled = false;
        $this->finalizingExecution = false;
        $this->booted = false;
        $this->flushed = false;
        $this->responseFinished = false;
        $this->ignored = false;
        $this->requestId = null;
        $this->start = null;
        $this->bootMethod = null;
        $this->context = [];
        $this->buffer = null;
        $this->seenExceptions = [];

        if (!$this->sinkInjected) {
            $this->sink = null;
        }
    }

    /**
     * Clears the current request/execution scope, keeping injected
     * dependencies (sink, breakers, finisher) and configuration reusable
     * across worker runs.
     */
    public function reset(): void {
        $this->resetRequest();
    }

    /**
     * Ends the client response so telemetry does not add latency.
     */
    public function finishResponse(): void {
        if ($this->responseFinished) {
            return;
        }

        $this->responseFinished = true;

        if ($this->finisher !== null) {
            ($this->finisher)();

            return;
        }

        if (function_exists('fastcgi_finish_request')) {
            fastcgi_finish_request();
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function requestRow(int $status, float $durationMs, float $weight, float $start): array {
        return [
            'request_id' => $this->requestId,
            'ts' => gmdate('Y-m-d H:i:s', (int) $start),
            'method' => self::cleanMethod(is_string($this->context['method'] ?? null) ? $this->context['method'] : $this->bootMethod),
            'route' => is_string($this->context['route'] ?? null) ? $this->context['route'] : self::UNMATCHED,
            'version' => is_int($this->context['version'] ?? null) ? $this->context['version'] : 0,
            'status' => $status,
            'duration_ms' => round($durationMs, 2),
            'memory_kb' => intdiv(memory_get_peak_usage(true), 1024),
            'user_id' => is_string($this->context['user_id'] ?? null) ? $this->context['user_id'] : null,
            'env' => $this->environmentName(),
            'app_release' => $this->release(),
            'dropped_events' => $this->buffer?->droppedEvents() ?? 0,
            'sample_weight' => $weight,
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function queryRows(Buffer $buffer, float $weight): array {
        $rows = [];

        foreach ($buffer->queries() as $query) {
            try {
                $sql = self::cut(SqlNormalizer::normalize($query['sql']), SqlNormalizer::MAX_LENGTH);
                $rows[] = $this->eventIdentity() + [
                    'ts' => gmdate('Y-m-d H:i:s', $query['ts']),
                    'sql_hash' => SqlNormalizer::hash($sql),
                    'sql_text' => $sql,
                    'duration_ms' => round($query['duration_ms'], 2),
                    'connection_name' => self::cut($query['connection'], 64),
                    'sample_weight' => $weight,
                ];
            } catch (Throwable) {
                // A bad event is dropped; the request row remains.
            }
        }

        return $rows;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function externalRows(Buffer $buffer, float $weight): array {
        $rows = [];

        foreach ($buffer->externals() as $call) {
            try {
                $rows[] = $this->eventIdentity() + [
                    'ts' => gmdate('Y-m-d H:i:s', $call['ts']),
                    'kind' => $call['kind'],
                    'target' => $call['target'],
                    'duration_ms' => round($call['duration_ms'], 2),
                    'status' => $call['status'],
                    'sample_weight' => $weight,
                ];
            } catch (Throwable) {
                // A bad event is dropped; the request row remains.
            }
        }

        return $rows;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function exceptionRows(Buffer $buffer, float $weight, float $start): array {
        $rows = [];
        $ts = gmdate('Y-m-d H:i:s', (int) $start);
        $storeMessage = (bool) $this->config->get(
            $this->nonHttp
                ? ($this->executionKind === 'job' ? 'jobs.storeExceptionMessage' : 'executions.storeExceptionMessage')
                : 'storeExceptionMessage',
            !$this->nonHttp,
        );

        foreach ($buffer->exceptions() as $event) {
            try {
                if (($event['throwable'] ?? null) instanceof Throwable) {
                    $described = ExceptionDescriber::describe($event['throwable'], $storeMessage);
                } elseif (is_array($event['fatal'] ?? null)) {
                    $described = ExceptionDescriber::fatal($event['fatal'], $storeMessage);
                } else {
                    continue;
                }

                $rows[] = $this->eventIdentity() + ['ts' => $ts] + $described + ['sample_weight' => $weight];
            } catch (Throwable) {
                // A bad event is dropped; the request row remains.
            }
        }

        return $rows;
    }

    /**
     * @return array<string, string>
     */
    private function eventIdentity(): array {
        if ($this->execution !== null) {
            $id = $this->execution['execution_id'] ?? null;

            return ['execution_id' => is_string($id) ? $id : null];
        }

        return ['request_id' => $this->requestId];
    }

    private function recordExternal(string $kind, string $target, float $durationMs, ?int $status): void {
        $kind = strtolower(trim($kind));

        if (!in_array($kind, self::EXTERNAL_KINDS, true)) {
            return;
        }

        if (is_nan($durationMs) || is_infinite($durationMs) || $durationMs < 0.0) {
            return;
        }

        $durationMs = self::clampDuration($durationMs);
        $target = $target !== '' && mb_check_encoding($target, 'UTF-8')
            ? self::cut($target, self::TARGET_MAX)
            : self::INVALID_TARGET;

        $this->buffer()->addExternal($kind, $target, $durationMs, $status, time());
    }

    private static function clampDuration(float $durationMs): float {
        if (is_nan($durationMs)) {
            return 0.0;
        }

        return min(self::DURATION_MAX_MS, max(0.0, $durationMs));
    }

    private static function toStatus(mixed $value): ?int {
        if (is_int($value)) {
            return $value;
        }

        if (is_string($value) && $value !== '' && strlen($value) <= 9 && ctype_digit($value)) {
            return (int) $value;
        }

        if (is_float($value) && is_finite($value) && floor($value) === $value && abs($value) < 1e9) {
            return (int) $value;
        }

        return null;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function readFatal(): ?array {
        try {
            $error = $this->fatalProvider !== null ? ($this->fatalProvider)() : error_get_last();

            if (!is_array($error) || !is_int($error['type'] ?? null)) {
                return null;
            }

            return ($error['type'] & self::FATAL_TYPES) !== 0 ? $error : null;
        } catch (Throwable) {
            return null;
        }
    }

    private function buffer(): Buffer {
        if ($this->buffer === null) {
            $maxEvents = $this->config->get('maxEventsPerRequest');
            $this->buffer = new Buffer(is_int($maxEvents) ? $maxEvents : 200);
        }

        return $this->buffer;
    }

    private function extractUserId(mixed $auth): ?string {
        try {
            if (!$this->config->get('storeUser')) {
                return null;
            }

            $property = $this->config->get('userIdProperty', 'id');

            if (!is_int($property) && (!is_string($property) || $property === '')) {
                return null;
            }

            $value = null;

            if (is_object($auth)) {
                $value = isset($auth->{$property}) ? $auth->{$property} : null;
            } elseif (is_array($auth)) {
                $value = $auth[$property] ?? null;
            }

            if (!is_int($value) && !is_string($value) && !is_float($value)) {
                return null;
            }

            return self::cut((string) $value, self::USER_MAX);
        } catch (Throwable) {
            return null;
        }
    }

    private static function cleanMethod(?string $method): string {
        $clean = substr((string) preg_replace('/[^A-Z]/', '', strtoupper((string) $method)), 0, self::METHOD_MAX);

        return $clean !== '' ? $clean : 'GET';
    }

    private static function cut(string $value, int $max): string {
        return mb_substr($value, 0, $max, 'UTF-8');
    }

    private function sink(): SinkInterface {
        return $this->sink ??= new DatabaseSink($this->config, $this->dbConfigs);
    }

    private function breaker(): CircuitBreaker {
        if ($this->nonHttp) {
            return $this->executionBreaker ??= $this->newBreaker('execution-db:');
        }

        return $this->breaker ??= $this->newBreaker('db:');
    }

    private function newBreaker(string $prefix): CircuitBreaker {
        $failures = $this->config->get('breaker.failures');
        $cooldown = $this->config->get('breaker.cooldownSeconds');

        return new CircuitBreaker(
            $prefix . $this->config->database(),
            is_int($failures) ? $failures : 3,
            is_int($cooldown) ? $cooldown : 300,
        );
    }

    /** @param array<string, list<array<string, mixed>>> $batch */
    private function handleWriteFailure(CircuitBreaker $breaker, Throwable $e, array $batch): void {
        $sink = $this->sink();

        if ($this->config->get('autoMigrate') === true && $sink instanceof DatabaseSink) {
            try {
                $missing = !$sink->schemaInstalled();
            } catch (Throwable) {
                $missing = false;
            }

            if ($missing) {
                $migrator = new AutoMigrator(
                    new Installer($this->config, $this->dbConfigs),
                    $this->environment ?? 'prd',
                );
                $result = $migrator->run();

                if ($result === AutoMigrator::LOCKED) {
                    return;
                }

                if ($result === AutoMigrator::MIGRATED) {
                    try {
                        $sink->write($batch);
                        $breaker->recordSuccess();
                    } catch (Throwable $retry) {
                        if ($breaker->recordFailure()) {
                            $this->logFailure($retry);
                        }
                    }

                    return;
                }

                if ($breaker->trip()) {
                    error_log('[Mammu][monitor] ' . ($result === AutoMigrator::REFUSED
                        ? 'Automatic migration refused in production; run monitor:install.'
                        : $migrator->lastError()));
                }

                return;
            }
        }

        if ($breaker->recordFailure()) {
            $this->logFailure($e);
        }
    }

    private function logFailure(Throwable $e): void {
        $cause = preg_replace('/\s+/', ' ', get_class($e) . ': ' . $e->getMessage());

        error_log(sprintf(
            '[Mammu][monitor] writes suspended for %ds after consecutive failures: %s.%s',
            (int) $this->config->get('breaker.cooldownSeconds'),
            substr((string) $cause, 0, 500),
            MissingTable::suffix($e),
        ));
    }

    /**
     * Fires the configured notifiers whose rules match the request. Without
     * `notifiers` it costs one config read; the heavy work only runs after the
     * response is closed. Never throws.
     */
    private function notify(int $status, float $durationMs, ?Buffer $buffer, float $start): void {
        try {
            $entries = $this->notifier()->entries();

            if ($entries === []) {
                return;
            }

            $facts = $this->notificationFacts($status, $durationMs, $buffer);
            $matched = $this->notifier()->matching($entries, $facts);

            if ($matched === []) {
                return;
            }

            if (!$this->nonHttp) {
                $this->finishResponse();
            }

            $this->notifier()->send($matched, $this->buildNotification($facts, $buffer, $start));
        } catch (Throwable) {
            // The monitor never breaks the application.
        }
    }

    /**
     * Cheap request facts used by `Rules` (without describing exceptions).
     *
     * @return array<string, mixed>
     */
    private function notificationFacts(int $status, float $durationMs, ?Buffer $buffer): array {
        $hasFatal = false;

        foreach ($buffer?->exceptions() ?? [] as $event) {
            if (is_array($event['fatal'] ?? null)) {
                $hasFatal = true;
                break;
            }
        }

        $hasExternalError = false;

        foreach ($buffer?->externals() ?? [] as $call) {
            if ($call['status'] === null || $call['status'] >= 500) {
                $hasExternalError = true;
                break;
            }
        }

        $kind = $this->execution['kind'] ?? 'http';

        return [
            'executionKind' => $kind,
            'command' => $this->executionKind === 'command' ? ($this->execution['name'] ?? '') : '',
            'job' => $this->executionKind === 'job' ? ($this->execution['name'] ?? '') : '',
            'executionFailed' => ($this->execution['outcome'] ?? '') === 'failure',
            'executionCancelled' => ($this->execution['outcome'] ?? '') === 'cancelled',
            'slowCommand' => $this->nonHttp
                && $this->executionKind === 'command'
                && $durationMs >= (float) $this->config->get('slowMs.command'),
            'slowJob' => $this->nonHttp
                && $this->executionKind === 'job'
                && $durationMs >= (float) $this->config->get('slowMs.job'),
            'status' => $status,
            'route' => $this->nonHttp ? '' : ($this->context['route'] ?? self::UNMATCHED),
            'method' => $this->nonHttp
                ? ''
                : self::cleanMethod(
                    is_string($this->context['method'] ?? null) ? $this->context['method'] : $this->bootMethod,
                ),
            'env' => $this->environmentName(),
            'hasException' => $buffer?->hasExceptions() ?? false,
            'hasFatal' => $hasFatal,
            'hasExternalError' => $hasExternalError,
            'slowRequest' => !$this->nonHttp && $durationMs >= (float) $this->config->get('slowMs.request'),
            'slowQuery' => $buffer !== null && $buffer->maxQueryMs() >= (float) $this->config->get('slowMs.query'),
            'slowExternal' => $buffer !== null
                && $buffer->maxExternalMs() >= (float) $this->config->get('slowMs.external'),
            'durationMs' => $durationMs,
        ];
    }

    /**
     * @param array<string, mixed> $facts
     */
    private function buildNotification(array $facts, ?Buffer $buffer, float $start): Notification {
        $storeMessage = (bool) $this->config->get(
            $this->nonHttp
                ? ($this->executionKind === 'job' ? 'jobs.storeExceptionMessage' : 'executions.storeExceptionMessage')
                : 'storeExceptionMessage',
            !$this->nonHttp,
        );

        $exceptions = [];

        foreach (array_slice($buffer?->exceptions() ?? [], 0, 5) as $event) {
            if (($event['throwable'] ?? null) instanceof Throwable) {
                $described = ExceptionDescriber::describe($event['throwable'], $storeMessage);
                $isFatal = false;
            } elseif (is_array($event['fatal'] ?? null)) {
                $described = ExceptionDescriber::fatal($event['fatal'], $storeMessage);
                $isFatal = true;
            } else {
                continue;
            }

            $exceptions[] = [
                'class' => $described['exception_class'],
                'message' => $described['message'],
                'file' => $described['file'],
                'line' => $described['line_no'],
                'traceHash' => $described['trace_hash'],
                'fatal' => $isFatal,
            ];
        }

        $externalErrors = [];

        foreach ($buffer?->externals() ?? [] as $call) {
            if ($call['status'] === null || $call['status'] >= 500) {
                $externalErrors[] = [
                    'kind' => $call['kind'],
                    'target' => $call['target'],
                    'status' => $call['status'],
                    'durationMs' => round($call['duration_ms'], 2),
                ];
            }
        }

        $reasons = [];

        foreach ([
            'executionFailed' => $facts['executionFailed'],
            'executionCancelled' => $facts['executionCancelled'],
            'slowCommand' => $facts['slowCommand'],
            'slowJob' => $facts['slowJob'],
            'status' => !$this->nonHttp && $facts['status'] >= 500,
            'exception' => $facts['hasException'],
            'fatal' => $facts['hasFatal'],
            'slowRequest' => $facts['slowRequest'],
            'slowQuery' => $facts['slowQuery'],
            'externalError' => $facts['hasExternalError'],
            'slowExternal' => $facts['slowExternal'],
        ] as $reason => $on) {
            if ($on) {
                $reasons[] = $reason;
            }
        }

        $release = $this->config->get('release');
        $kind = $this->execution['kind'] ?? 'http';

        return new Notification(
            reasons: $reasons,
            requestId: (string) $this->requestId,
            route: (string) $facts['route'],
            method: (string) $facts['method'],
            status: (int) $facts['status'],
            durationMs: (float) $facts['durationMs'],
            env: (string) $facts['env'],
            release: is_scalar($release) && !is_bool($release)
                ? self::cut((string) $release, self::RELEASE_MAX)
                : null,
            userId: is_string($this->context['user_id'] ?? null) ? $this->context['user_id'] : null,
            exceptions: $exceptions,
            externalErrors: $externalErrors,
            fingerprint: $this->nonHttp
                ? sha1(
                    $this->executionKind . '|' . ($this->execution['name'] ?? '') . '|'
                    . ($this->execution['outcome'] ?? '') . '|' . ($exceptions[0]['traceHash'] ?? implode(',', $reasons)),
                )
                : ($exceptions !== []
                    ? $exceptions[0]['traceHash']
                    : sha1($facts['route'] . '|' . $facts['status'])),
            occurredAt: new DateTimeImmutable('@' . (int) $start),
            executionKind: $kind,
            executionId: is_string($this->execution['execution_id'] ?? null)
                ? $this->execution['execution_id']
                : null,
            correlationId: is_string($this->execution['correlation_id'] ?? null)
                ? $this->execution['correlation_id']
                : null,
            command: $this->executionKind === 'command' && is_string($this->execution['name'] ?? null)
                ? $this->execution['name']
                : null,
            job: $this->executionKind === 'job' && is_string($this->execution['name'] ?? null)
                ? $this->execution['name']
                : null,
            outcome: is_string($this->execution['outcome'] ?? null) ? $this->execution['outcome'] : null,
            exitCode: is_int($this->execution['exit_code'] ?? null) ? $this->execution['exit_code'] : null,
        );
    }

    private function notifier(): Dispatcher {
        return $this->notifier ??= new Dispatcher($this->config);
    }

    private function environmentName(): string {
        return is_string($this->environment) && $this->environment !== ''
            ? self::cut($this->environment, self::ENV_MAX)
            : 'dev';
    }

    private function release(): ?string {
        $release = $this->config->get('release');

        return is_scalar($release) && !is_bool($release)
            ? self::cut((string) $release, self::RELEASE_MAX)
            : null;
    }

    private static function stringOr(mixed $value, string $default): string {
        return is_string($value) && $value !== '' ? $value : $default;
    }
}
