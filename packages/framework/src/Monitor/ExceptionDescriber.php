<?php

declare(strict_types=1);

namespace Mammu\Monitor;

use PDOException;
use Throwable;

/**
 * Converts an exception (or a fatal from `error_get_last()`) into the fields of
 * a `mammu_monitor_exceptions` row.
 *
 * Privacy: the trace is built from `getTrace()` WITHOUT frame arguments
 * (never `getTraceAsString()`, which prints argument values). It includes the
 * `getPrevious()` chain, because the Router wraps controller failures in
 * another exception.
 *
 * Messages from `\PDOException` (the main one and the chained ones) and from
 * fatals go through `scrubMessage()`, because drivers usually embed row values
 * (e.g. `Duplicate entry 'jane@x.com'`). Application messages are stored as
 * they came, unless `$storeMessage` is false (then no message is stored, not
 * even in the "Caused by" lines).
 *
 * Never throws: any internal failure returns minimal valid fields.
 */
final class ExceptionDescriber {
    /** Column limits of `mammu_monitor_exceptions` (in characters; the trace in bytes). */
    public const MAX_CLASS = 191;
    public const MAX_MESSAGE = 500;
    public const MAX_FILE = 255;
    public const MAX_TRACE_BYTES = 16384;

    /** Maximum links of the `getPrevious()` chain included in the trace. */
    public const MAX_PREVIOUS = 20;

    /** How many top frames go into trace_hash (only "Class::function"). */
    public const HASH_FRAMES = 3;

    private const SUFFIX = '... [truncated]';

    /** Byte ceiling for scrubMessage() input (bounds the regex cost). */
    private const SCRUB_INPUT_BYTES = self::MAX_MESSAGE * 8;

    /**
     * Describes an exception: class, message (scrubbed if PDO), location,
     * argument-free trace (with the `getPrevious()` chain) and `trace_hash`.
     *
     * @param bool $storeMessage false stores an empty message (including in the chain)
     * @return array{exception_class: string, message: string, file: string, line_no: int, trace: string, trace_hash: string}
     */
    public static function describe(Throwable $e, bool $storeMessage = true): array {
        try {
            $class = get_class($e);
            $file = (string) $e->getFile();
            $line = (int) $e->getLine();

            // Grouping: class + throw site + the first 3 frames as
            // "Class::function" (without caller file/line), so the same bug
            // reached through different paths gets the same hash.
            $hashParts = [];
            foreach (array_slice($e->getTrace(), 0, self::HASH_FRAMES) as $frame) {
                $hashParts[] = self::frameName($frame);
            }

            return [
                'exception_class' => self::cut($class, self::MAX_CLASS),
                'message' => self::messageOf($e, $storeMessage),
                'file' => self::cut($file, self::MAX_FILE),
                'line_no' => $line,
                'trace' => self::buildTrace($e, $storeMessage),
                'trace_hash' => sha1($class . '|' . $file . ':' . $line . '|' . implode('|', $hashParts)),
            ];
        } catch (Throwable) {
            return self::minimal('Exception', '', 0);
        }
    }

    /**
     * Describes a fatal error as `FatalError`: message up to `Stack trace:`,
     * scrubbed by scrubMessage(), empty trace and hash by file:line.
     *
     * @param array<string, mixed> $error error_get_last() shape
     * @param bool $storeMessage false stores an empty message
     * @return array{exception_class: string, message: string, file: string, line_no: int, trace: string, trace_hash: string}
     */
    public static function fatal(array $error, bool $storeMessage = true): array {
        try {
            $message = (string) ($error['message'] ?? '');
            $pos = strpos($message, 'Stack trace:');
            if ($pos !== false) {
                $message = substr($message, 0, $pos);
            }
            $file = (string) ($error['file'] ?? '');
            $line = (int) ($error['line'] ?? 0);

            return [
                'exception_class' => 'FatalError',
                'message' => $storeMessage ? self::cut(self::scrubMessage(trim($message)), self::MAX_MESSAGE) : '',
                'file' => self::cut($file, self::MAX_FILE),
                'line_no' => $line,
                'trace' => '',
                'trace_hash' => sha1('FatalError|' . $file . ':' . $line),
            ];
        } catch (Throwable) {
            return self::minimal('FatalError', '', 0);
        }
    }

    /**
     * Removes data values from a database/fatal error message while keeping
     * structural words. Replaced by `?`:
     * - parenthesized lists after `)=(` (`Key (col)=(...)`, PostgreSQL),
     *   `value is (` (SQL Server) and `row contains (` (PostgreSQL): from the
     *   first of those markers to the LAST `)` in the message, across line
     *   breaks; without a `)` after it, to the end of the message;
     * - MySQL formats anchored on the following text (`Duplicate entry '...'
     *   for key`, `Incorrect ... value: '...' for column`, `Truncated
     *   incorrect ... value: '...'`): from the quote after `entry `/`value: `
     *   to the last occurrence of `' for key `/`' for column ` (without an
     *   anchor, to the last quote), so apostrophes in the value leave no
     *   fragments;
     * - SQL Server conversion (`converting the varchar value '...' to data
     *   type`): from the quote after `value ` to the last occurrence of
     *   `' to data type ` (without an anchor, generic rule);
     * - `: "..."` (PostgreSQL, which does not escape inner double quotes): to
     *   the last `"` on the same line;
     * - the content of `'...'` and `"..."` (a doubled quote `''` and `\'` do
     *   not close; an unclosed quote consumes the rest);
     * - numbers after `value`, `=` or `:`.
     *
     * When in doubt it redacts too much (e.g. `doesn't` consumes the rest of
     * the message). Linear cost: the input is bounded by SCRUB_INPUT_BYTES
     * before anything else; the quote scan only moves forward, and reverse
     * searches (`strrpos`) are bounded: the last anchor of each kind is
     * computed once per message, and the search for the last `"` on a line
     * only walks that line. Never throws: on failure it returns an empty
     * string.
     */
    public static function scrubMessage(string $message): string {
        try {
            $s = mb_scrub(substr($message, 0, self::SCRUB_INPUT_BYTES), 'UTF-8');

            // 1. Parenthesized value lists: from the first marker to the
            //    last ")" in the message (including line breaks) or to the end
            if (preg_match('/\)=\(|value is \(|row contains \(/i', $s, $m, PREG_OFFSET_CAPTURE) === 1) {
                $start = $m[0][1] + strlen($m[0][0]);
                $close = strrpos($s, ')');
                $s = substr($s, 0, $start) . '?'
                    . ($close !== false && $close >= $start ? substr($s, $close) : '');
            }

            // 2. Content between single or double quotes
            $out = '';
            $n = strlen($s);
            $i = 0;
            $lastAnchor = [];
            while ($i < $n) {
                $run = strcspn($s, '\'"', $i);
                $out .= substr($s, $i, $run);
                $i += $run;
                if ($i >= $n) {
                    break;
                }
                $quote = $s[$i];
                $out .= $quote . '?';
                $end = $quote === "'"
                    ? self::anchoredEnd($s, $i, $lastAnchor)
                    : self::colonQuoteEnd($s, $i);
                if ($end === null) {
                    $end = self::closingQuote($s, $i);
                }
                if ($end === false) {
                    break; // unclosed quote: discard the rest
                }
                $out .= $quote;
                $i = $end + 1;
            }

            // 3. Numbers after "value", "=" or ":"
            return (string) preg_replace('/(\bvalue\s*|[=:]\s*)[-+]?\d[\w.]*/i', '$1?', $out);
        } catch (Throwable) {
            return '';
        }
    }

    /**
     * End of the value of an anchored format (`entry '...' for key`,
     * `value: '...' for column` on MySQL; `value '...' to data type` on SQL
     * Server), given the opening quote index: the last anchor in the message
     * or, without one, the last quote (MySQL) or null (SQL Server, generic
     * rule). Null when the quote does not open one of those formats; false
     * when there is no closing quote. `$last` stores the `strrpos` of each
     * anchor, so each reverse search runs once per message.
     *
     * @param array<string, int|false> $last
     */
    private static function anchoredEnd(string $s, int $open, array &$last): int|false|null {
        $before = strtolower(substr($s, max(0, $open - 7), min(7, $open)));
        $fallbackToLastQuote = true;
        if (str_ends_with($before, 'entry ')) {
            $anchor = "' for key ";
        } elseif (str_ends_with($before, 'value: ')) {
            $anchor = "' for column ";
        } elseif (str_ends_with($before, 'value ')) {
            $anchor = "' to data type ";
            $fallbackToLastQuote = false;
        } else {
            return null;
        }
        $end = $last[$anchor] ??= strrpos($s, $anchor);
        if ($end === false || $end <= $open) {
            if (!$fallbackToLastQuote) {
                return null;
            }
            $end = $last["'"] ??= strrpos($s, "'");
        }
        return $end !== false && $end > $open ? $end : false;
    }

    /**
     * For `: "...` (PostgreSQL does not escape inner `"`): index of the last `"`
     * on the same line, if it is after the opening quote; otherwise null
     * (generic rule). Only walks the opening line.
     */
    private static function colonQuoteEnd(string $s, int $open): ?int {
        if ($open < 2 || substr($s, $open - 2, 2) !== ': ') {
            return null;
        }
        $n = strlen($s);
        $eol = strpos($s, "\n", $open);
        $eol = $eol === false ? $n : $eol;
        $end = strrpos($s, '"', $eol - $n - 1);
        return $end !== false && $end > $open ? $end : null;
    }

    /**
     * Index of the quote that closes the one opened at `$open`, skipping `\x`
     * and the doubled quote (`''`/`""`). False when it does not close. Always
     * moves forward: linear cost.
     */
    private static function closingQuote(string $s, int $open): int|false {
        $quote = $s[$open];
        $n = strlen($s);
        $j = $open + 1;
        while ($j < $n) {
            $j += strcspn($s, $quote . '\\', $j);
            if ($j >= $n) {
                return false;
            }
            if ($s[$j] === '\\') {
                $j += 2;
                continue;
            }
            if ($j + 1 < $n && $s[$j + 1] === $quote) {
                $j += 2;
                continue;
            }
            return $j;
        }
        return false;
    }

    /** Exception message to store: empty, scrubbed (PDO) or as it came. */
    private static function messageOf(Throwable $e, bool $storeMessage): string {
        if (!$storeMessage) {
            return '';
        }
        $message = $e->getMessage();
        if ($e instanceof PDOException) {
            $message = self::scrubMessage($message);
        }
        return self::cut($message, self::MAX_MESSAGE);
    }

    /**
     * "Class::function" of a frame (missing keys become empty). PHP 8.4
     * closures (`{closure:file:line}`) become `{closure}` so the line is not
     * reintroduced into the hash.
     *
     * @param array<string, mixed> $frame
     */
    private static function frameName(array $frame): string {
        $fn = is_string($frame['function'] ?? null) ? $frame['function'] : '';
        if (str_starts_with($fn, '{closure')) {
            $fn = '{closure}';
        }
        $cls = is_string($frame['class'] ?? null) ? $frame['class'] : '';
        return $cls !== '' ? $cls . '::' . $fn : $fn;
    }

    /** Cuts at UTF-8 characters without breaking multibyte; tolerates invalid input. */
    private static function cut(string $s, int $max): string {
        // Bound before scrubbing so megabytes are not processed
        $s = substr($s, 0, $max * 4 + 4);
        $s = mb_scrub($s, 'UTF-8');
        return mb_substr($s, 0, $max, 'UTF-8');
    }

    private static function buildTrace(Throwable $e, bool $storeMessage): string {
        $out = '';
        $over = false;
        $seen = [];
        $current = $e;
        $links = 0;

        while ($current !== null) {
            $id = spl_object_id($current);
            if (isset($seen[$id])) {
                break;
            }
            $seen[$id] = true;

            if ($current !== $e) {
                $out .= "\n\nCaused by: " . get_class($current)
                    . ($storeMessage ? ': ' . self::messageOf($current, true) : '')
                    . ' (' . self::cut((string) $current->getFile(), self::MAX_FILE) . ':' . $current->getLine() . ")\n";
            }

            $i = 0;
            foreach ($current->getTrace() as $frame) {
                $fn = $frame['function'];
                $cls = isset($frame['class']) ? $frame['class'] . ($frame['type'] ?? '::') : '';
                $where = isset($frame['file']) ? $frame['file'] . '(' . ($frame['line'] ?? 0) . ')' : '[internal function]';
                $out .= ($i === 0 ? '' : "\n") . '#' . $i . ' ' . $where . ': ' . $cls . $fn . '()';
                $i++;
                if (strlen($out) > self::MAX_TRACE_BYTES) {
                    $over = true;
                    break 2;
                }
            }

            $current = $current->getPrevious();
            if ($current !== null && ++$links > self::MAX_PREVIOUS) {
                $over = true;
                break;
            }
        }

        if (!$over && strlen($out) <= self::MAX_TRACE_BYTES) {
            return $out;
        }

        return mb_strcut($out, 0, self::MAX_TRACE_BYTES - strlen(self::SUFFIX), 'UTF-8') . self::SUFFIX;
    }

    /** @return array{exception_class: string, message: string, file: string, line_no: int, trace: string, trace_hash: string} */
    private static function minimal(string $class, string $file, int $line): array {
        return [
            'exception_class' => $class,
            'message' => '',
            'file' => $file,
            'line_no' => $line,
            'trace' => '',
            'trace_hash' => sha1($class . '|' . $file . ':' . $line),
        ];
    }
}
