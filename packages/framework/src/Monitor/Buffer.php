<?php

declare(strict_types=1);

namespace Mammu\Monitor;

/**
 * In-memory buffer of the events for one request (queries, external calls and exceptions).
 *
 * It has caps to bound memory usage; overflow is counted in droppedEvents().
 * It never throws and never inspects the event contents.
 */
final class Buffer {
    /** Cap of exceptions kept per request (the fatal does not count: see addFatal()). */
    public const EXCEPTION_CAP = 20;

    /** Maximum size (in characters) of the raw SQL kept per query. */
    public const RAW_SQL_MAX = 8000;

    private int $maxEvents;
    /** @var array<int, array{sql: string, duration_ms: float, connection: string, ts: int}> */
    private array $queries = [];
    /** @var array<int, array<mixed>> */
    private array $exceptions = [];
    /** @var array<int, array{kind: string, target: string, duration_ms: float, status: ?int, ts: int}> */
    private array $externals = [];
    private float $maxQueryMs = 0.0;
    private float $maxExternalMs = 0.0;
    private int $dropped = 0;

    /**
     * @param int $maxEvents cap per event kind (`maxEventsPerRequest`; minimum 1):
     *                       queries and external calls have separate budgets
     */
    public function __construct(int $maxEvents) {
        $this->maxEvents = max(1, $maxEvents);
    }

    /**
     * Keeps an executed query (raw SQL cut at RAW_SQL_MAX). Above the cap the
     * query is dropped and counted in droppedEvents(), but its duration still
     * updates maxQueryMs().
     *
     * @param string $connection config['db'] key
     * @param int    $ts         Unix timestamp of the end of execution
     */
    public function addQuery(string $sql, float $durationMs, string $connection, int $ts): void {
        // The longest duration is always recorded, even when the query is dropped.
        if ($durationMs > $this->maxQueryMs) {
            $this->maxQueryMs = $durationMs;
        }

        if (count($this->queries) >= $this->maxEvents) {
            $this->dropped++;
            return;
        }

        $this->queries[] = [
            'sql' => self::cut($sql),
            'duration_ms' => $durationMs,
            'connection' => $connection,
            'ts' => $ts,
        ];
    }

    /** @return array<int, array{sql: string, duration_ms: float, connection: string, ts: int}> */
    public function queries(): array {
        return $this->queries;
    }

    /** Longest query duration seen in the request, including dropped ones. */
    public function maxQueryMs(): float {
        return $this->maxQueryMs;
    }

    /**
     * Keeps an external call (HTTP, e-mail, storage). Above the cap the call is
     * dropped and counted in droppedEvents(), but its duration still updates
     * maxExternalMs().
     *
     * @param string   $kind   `http`, `mail` or `storage` (already validated by the Monitor)
     * @param string   $target safe label (already cut by the Monitor)
     * @param int|null $status received status code; null on failure
     * @param int      $ts     Unix timestamp of the end of the call
     */
    public function addExternal(string $kind, string $target, float $durationMs, ?int $status, int $ts): void {
        // The longest duration is always recorded, even when the call is dropped.
        if ($durationMs > $this->maxExternalMs) {
            $this->maxExternalMs = $durationMs;
        }

        if (count($this->externals) >= $this->maxEvents) {
            $this->dropped++;
            return;
        }

        $this->externals[] = [
            'kind' => $kind,
            'target' => $target,
            'duration_ms' => $durationMs,
            'status' => $status,
            'ts' => $ts,
        ];
    }

    /** @return array<int, array{kind: string, target: string, duration_ms: float, status: ?int, ts: int}> */
    public function externals(): array {
        return $this->externals;
    }

    /** Longest external call duration seen in the request, including dropped ones. */
    public function maxExternalMs(): float {
        return $this->maxExternalMs;
    }

    /**
     * Keeps an exception event, respecting EXCEPTION_CAP.
     *
     * @param array<mixed> $event Kept as it came.
     * @return bool true if kept; false if dropped (counted in droppedEvents())
     */
    public function addException(array $event): bool {
        if (count($this->exceptions) >= self::EXCEPTION_CAP) {
            $this->dropped++;
            return false;
        }

        $this->exceptions[] = $event;
        return true;
    }

    /**
     * Keeps the request fatal error ignoring the cap (at most cap + 1 entries):
     * it is the event that brought the request down and is never dropped.
     *
     * @param array<mixed> $event Kept as it came.
     */
    public function addFatal(array $event): void {
        $this->exceptions[] = $event;
    }

    /** @return array<int, array<mixed>> */
    public function exceptions(): array {
        return $this->exceptions;
    }

    /** Total dropped events (queries, external calls and exceptions above the caps). */
    public function droppedEvents(): int {
        return $this->dropped;
    }

    /** Whether any exception (or fatal) is kept. */
    public function hasExceptions(): bool {
        return $this->exceptions !== [];
    }

    /** Cuts the SQL at RAW_SQL_MAX characters without splitting a UTF-8 character. */
    private static function cut(string $sql): string {
        // Avoids cost on SQL clearly below the cap (1 byte >= 1 character).
        if (strlen($sql) <= self::RAW_SQL_MAX) {
            return mb_check_encoding($sql, 'UTF-8') ? $sql : self::sanitize($sql);
        }

        // Bounds the work to a prefix: RAW_SQL_MAX characters fit in
        // RAW_SQL_MAX * 4 bytes (at most 4 bytes per UTF-8 character). A
        // character split at the end of the prefix becomes '?' beyond the cut.
        $sql = substr($sql, 0, self::RAW_SQL_MAX * 4);

        if (!mb_check_encoding($sql, 'UTF-8')) {
            $sql = self::sanitize($sql);
        }

        return mb_substr($sql, 0, self::RAW_SQL_MAX, 'UTF-8');
    }

    /** Replaces invalid sequences with '?' to guarantee valid UTF-8. */
    private static function sanitize(string $sql): string {
        $prev = mb_substitute_character();
        mb_substitute_character(0x3F);
        $clean = mb_convert_encoding($sql, 'UTF-8', 'UTF-8');
        mb_substitute_character($prev);
        return $clean;
    }
}
