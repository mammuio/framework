<?php

declare(strict_types=1);

namespace Mammu\Monitor;

use Throwable;

/**
 * Normalizes SQL so it can become a grouping key without sensitive data.
 *
 * SQL executed by the framework may contain interpolated values in the text
 * (`Read::exe(free: true)`, QueryBuilder), so no literal may survive:
 * strings, numbers, hexadecimal values and dollar quotes become `?`.
 * It also collapses `IN (...)` lists made only of literals/placeholders into
 * `IN (?)`, repeated `VALUES (...)` tuples into `VALUES (?)`, removes comments,
 * collapses whitespace and cuts at 2000 characters (without breaking UTF-8).
 *
 * Implemented as a single-pass tokenizer (no global regex), with linear cost
 * on the input size. It never throws: on an unexpected failure it returns an
 * empty string. When in doubt the tokenizer always errs on the side of
 * redacting too much (e.g. `\` escapes inside any string, unterminated quotes
 * consume the rest of the input).
 *
 * Known limitation: `"..."` is treated as an identifier (SQL and PostgreSQL
 * default) and copied unchanged, except in value position (see
 * doubleQuoteIsValue(): after a comparison, LIKE/ILIKE, THEN/ELSE or inside an
 * IN list), where it becomes `?`. On MySQL without ANSI_QUOTES, a string in
 * double quotes outside those positions (e.g. a function argument) would
 * survive.
 */
final class SqlNormalizer {
    /** Maximum length (in characters) of the normalized SQL (`sql_text`). */
    public const MAX_LENGTH = 2000;

    /** Output byte ceiling of the intermediate result: at most 4 bytes per UTF-8 character. */
    private const BYTE_BUDGET = self::MAX_LENGTH * 4 + 4;

    /** Words after which `-5`/`+5` is a signed number (and not a subtraction). */
    private const SIGN_KEYWORDS = [
        'SELECT' => true, 'WHERE' => true, 'AND' => true, 'OR' => true, 'NOT' => true,
        'ON' => true, 'SET' => true, 'THEN' => true, 'ELSE' => true, 'WHEN' => true,
        'CASE' => true, 'BY' => true, 'LIMIT' => true, 'OFFSET' => true, 'BETWEEN' => true,
        'IS' => true, 'LIKE' => true, 'ILIKE' => true, 'IN' => true, 'VALUES' => true,
        'HAVING' => true, 'RETURN' => true, 'AS' => true, 'TOP' => true, 'DEFAULT' => true,
    ];

    // Renderer states
    private const NORMAL = 0;
    private const AFTER_IN = 1;
    private const IN_LIST = 2;
    private const AFTER_VALUES = 3;
    private const VALUES_TUPLE = 4;
    private const AFTER_TUPLE = 5;
    private const AFTER_TUPLE_COMMA = 6;

    private static ?string $wordChars = null;

    private string $s;
    private int $n;
    private int $i = 0;
    private ?string $prevType = null;
    private string $prevUpper = '';
    private string $out = '';

    private int $state = self::NORMAL;
    private string $buf = '';
    private bool $bufHasValue = false;
    private bool $lpSpace = false;
    private int $depth = 0;
    private bool $commaSpace = false;

    private function __construct(string $sql) {
        $this->s = $sql;
        $this->n = strlen($sql);
    }

    /**
     * Normalizes the SQL. Never throws; the result has at most 2000 characters.
     */
    public static function normalize(string $sql): string {
        try {
            if ($sql === '') {
                return '';
            }
            $normalizer = new self(self::scrubUtf8($sql));
            return self::truncate($normalizer->run());
        } catch (Throwable) {
            return '';
        }
    }

    /**
     * Grouping hash of the already normalized SQL (sha1, 40 hex characters).
     */
    public static function hash(string $normalized): string {
        return sha1($normalized);
    }

    /**
     * Replaces invalid UTF-8 bytes with `?` (linear, without warnings).
     */
    private static function scrubUtf8(string $sql): string {
        if (preg_match('//u', $sql) === 1) {
            return $sql;
        }
        if (function_exists('mb_scrub')) {
            return mb_scrub($sql, 'UTF-8');
        }
        // Without mbstring: drop any non-ASCII byte (redacts too much, never too little).
        return (string) preg_replace('/[\x80-\xff]/', '?', $sql);
    }

    /**
     * Cuts at MAX_LENGTH characters without breaking a multibyte character.
     */
    private static function truncate(string $out): string {
        if (strlen($out) <= self::MAX_LENGTH) {
            return $out;
        }
        if (function_exists('mb_substr')) {
            $out = mb_substr($out, 0, self::MAX_LENGTH, 'UTF-8');
        } elseif (preg_match('/\A.{0,' . self::MAX_LENGTH . '}/su', $out, $m) === 1) {
            $out = $m[0];
        } else {
            $out = '';
        }
        return rtrim($out, ' ');
    }

    /**
     * Characters that keep an identifier/word going (includes UTF-8 bytes).
     */
    private static function wordChars(): string {
        if (self::$wordChars === null) {
            $chars = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789_$@';
            for ($b = 0x80; $b <= 0xff; $b++) {
                $chars .= chr($b);
            }
            self::$wordChars = $chars;
        }
        return self::$wordChars;
    }

    private static function isWordStart(string $c): bool {
        if ($c === '') {
            return false;
        }
        $o = ord($c);
        return ($o >= 65 && $o <= 90) || ($o >= 97 && $o <= 122) || $o === 95 || $o === 64 || $o >= 0x80;
    }

    private static function isDigit(string $c): bool {
        return $c !== '' && $c >= '0' && $c <= '9';
    }

    private function at(int $pos): string {
        return $pos < $this->n ? $this->s[$pos] : '';
    }

    // ------------------------------------------------------------------
    // Renderer (state machine over the tokens)
    // ------------------------------------------------------------------

    private function run(): string {
        while (strlen($this->out) < self::BYTE_BUDGET) {
            $token = $this->next();
            if ($token === null) {
                break;
            }
            $this->process($token[0], $token[1], $token[2]);
        }
        $this->finish();
        return $this->out;
    }

    private function emit(string $text, bool $space): void {
        if ($space && $this->out !== '') {
            $this->out .= ' ';
        }
        $this->out .= $text;
    }

    private static function render(string $type, string $text): string {
        return $type === 'lit' ? '?' : $text;
    }

    private function process(string $type, string $text, bool $space): void {
        switch ($this->state) {
            case self::AFTER_IN:
                if ($type === 'lp') {
                    $this->state = self::IN_LIST;
                    $this->buf = '';
                    $this->bufHasValue = false;
                    $this->lpSpace = $space;
                    return;
                }
                $this->state = self::NORMAL;
                break;

            case self::IN_LIST:
                if ($type === 'lit' || $type === 'ph' || $type === 'comma') {
                    if ($space && $this->buf !== '') {
                        $this->buf .= ' ';
                    }
                    $this->buf .= self::render($type, $text);
                    $this->bufHasValue = $this->bufHasValue || $type !== 'comma';
                    return;
                }
                if ($type === 'rp' && $this->bufHasValue) {
                    $this->emit('(?)', true);
                    $this->state = self::NORMAL;
                    return;
                }
                // Not a pure list of literals: flush what was held back.
                $this->flushInList();
                $this->state = self::NORMAL;
                break;

            case self::AFTER_VALUES:
                if ($type === 'lp') {
                    $this->state = self::VALUES_TUPLE;
                    $this->depth = 1;
                    return;
                }
                $this->state = self::NORMAL;
                break;

            case self::VALUES_TUPLE:
                if ($type === 'lp') {
                    $this->depth++;
                } elseif ($type === 'rp' && --$this->depth === 0) {
                    $this->state = self::AFTER_TUPLE;
                }
                return;

            case self::AFTER_TUPLE:
                if ($type === 'comma') {
                    $this->state = self::AFTER_TUPLE_COMMA;
                    $this->commaSpace = $space;
                    return;
                }
                $this->emit('(?)', true);
                $this->state = self::NORMAL;
                break;

            case self::AFTER_TUPLE_COMMA:
                if ($type === 'lp') {
                    $this->state = self::VALUES_TUPLE;
                    $this->depth = 1;
                    return;
                }
                $this->emit('(?)', true);
                $this->emit(',', $this->commaSpace);
                $this->state = self::NORMAL;
                break;
        }

        // Estado NORMAL
        $this->emit(self::render($type, $text), $space);
        if ($type === 'word') {
            if ($this->prevUpper === 'IN') {
                $this->state = self::AFTER_IN;
            } elseif ($this->prevUpper === 'VALUES') {
                $this->state = self::AFTER_VALUES;
            }
        }
    }

    private function flushInList(): void {
        $this->emit('(', $this->lpSpace);
        $this->out .= $this->buf;
        $this->buf = '';
    }

    private function finish(): void {
        switch ($this->state) {
            case self::IN_LIST:
                $this->flushInList();
                break;
            case self::VALUES_TUPLE:
            case self::AFTER_TUPLE:
                $this->emit('(?)', true);
                break;
            case self::AFTER_TUPLE_COMMA:
                $this->emit('(?)', true);
                $this->emit(',', $this->commaSpace);
                break;
        }
        $this->state = self::NORMAL;
    }

    // ------------------------------------------------------------------
    // Tokenizador
    // ------------------------------------------------------------------

    /**
     * Next token as [type, text, spaceBefore] or null at the end.
     * Types: word, lit, ph, qid, op, lp, rp, comma.
     *
     * @return array{0: string, 1: string, 2: bool}|null
     */
    private function next(): ?array {
        $space = false;
        while ($this->i < $this->n) {
            $c = $this->s[$this->i];
            $o = ord($c);
            if ($o <= 32 || $o === 127) {
                $space = true;
                $this->i++;
                continue;
            }
            $d = $this->at($this->i + 1);
            if (($c === '-' && $d === '-') || ($c === '#' && !self::isWordStart($d) && $d !== '#')) {
                $end = strpos($this->s, "\n", $this->i);
                $this->i = $end === false ? $this->n : $end + 1;
                $space = true;
                continue;
            }
            if ($c === '/' && $d === '*') {
                $end = strpos($this->s, '*/', $this->i + 2);
                $this->i = $end === false ? $this->n : $end + 2;
                $space = true;
                continue;
            }
            break;
        }
        if ($this->i >= $this->n) {
            return null;
        }

        [$type, $text] = $this->scan();
        $this->prevType = $type;
        $this->prevUpper = ($type === 'word' || $type === 'op') ? strtoupper($text) : '';
        return [$type, $text, $space];
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function scan(): array {
        $start = $this->i;
        $c = $this->s[$start];
        $d = $this->at($start + 1);

        if ($c === "'") {
            $this->i = $this->skipString($start);
            return ['lit', '?'];
        }

        if (self::isDigit($c) || ($c === '.' && self::isDigit($d))) {
            $this->i = $this->skipNumber($start);
            return ['lit', '?'];
        }

        if (($c === '-' || $c === '+') && $this->signAllowed()
            && (self::isDigit($d) || ($d === '.' && self::isDigit($this->at($start + 2))))
        ) {
            $this->i = $this->skipNumber($start + 1);
            return ['lit', '?'];
        }

        if (self::isWordStart($c) || $c === '#') {
            $p = $start + strspn($this->s, '#', $start);
            $p += strspn($this->s, self::wordChars(), $p);
            // Prefixos de string: E'..' (PostgreSQL), N'..', X'..', B'..'
            if ($p - $start === 1 && stripos('ENXB', $c) !== false && $this->at($p) === "'") {
                $this->i = $this->skipString($p);
                return ['lit', '?'];
            }
            $this->i = $p;
            return ['word', substr($this->s, $start, $p - $start)];
        }

        switch ($c) {
            case '"':
            case '`':
                return $this->scanQuotedIdentifier($start, $c);
            case '[':
                return $this->scanBracket($start);
            case '$':
                return $this->scanDollar($start);
            case '?':
                $this->i = $start + 1;
                return ['ph', '?'];
            case ':':
                if ($d === ':') {
                    $this->i = $start + 2;
                    return ['op', '::'];
                }
                if (self::isWordStart($d)) {
                    $p = $start + 1 + strspn($this->s, self::wordChars(), $start + 1);
                    $this->i = $p;
                    return ['ph', substr($this->s, $start, $p - $start)];
                }
                break;
            case '(':
                $this->i = $start + 1;
                return ['lp', '('];
            case ')':
                $this->i = $start + 1;
                return ['rp', ')'];
            case ',':
                $this->i = $start + 1;
                return ['comma', ','];
        }

        $this->i = $start + 1;
        return ['op', $c];
    }

    /**
     * `-`/`+` followed by a digit is a sign (not a binary operator) when it
     * comes after an operator, `(`, `,`, a keyword, or at the beginning.
     */
    private function signAllowed(): bool {
        return match ($this->prevType) {
            null, 'op', 'lp', 'comma' => true,
            'word' => isset(self::SIGN_KEYWORDS[$this->prevUpper]),
            default => false,
        };
    }

    /**
     * Skips a '...' string from the opening quote; accepts '' and \'.
     * Unterminated: consumes the rest of the input.
     */
    private function skipString(int $open): int {
        $j = $open + 1;
        while (true) {
            $k = $j + strcspn($this->s, "'\\", $j);
            if ($k >= $this->n) {
                return $this->n;
            }
            if ($this->s[$k] === '\\') {
                $j = $k + 2;
                continue;
            }
            if ($this->at($k + 1) === "'") {
                $j = $k + 2;
                continue;
            }
            return $k + 1;
        }
    }

    /**
     * Skips a number (integer, decimal, exponent, 0x hex) and any word
     * character glued to it (e.g. `123abc`).
     */
    private function skipNumber(int $p): int {
        $x = $this->at($p + 1);
        if ($this->s[$p] === '0' && ($x === 'x' || $x === 'X')) {
            $p += 2;
        } else {
            $p += strspn($this->s, '0123456789', $p);
            if ($this->at($p) === '.') {
                $p++;
                $p += strspn($this->s, '0123456789', $p);
            }
            $e = $this->at($p);
            if ($e === 'e' || $e === 'E') {
                $q = $p + 1;
                $sign = $this->at($q);
                if ($sign === '+' || $sign === '-') {
                    $q++;
                }
                if (self::isDigit($this->at($q))) {
                    $p = $q + strspn($this->s, '0123456789', $q);
                }
            }
        }
        return $p + strspn($this->s, self::wordChars(), $p);
    }

    /**
     * "..." or `...` copied unchanged (doubled quotes escape).
     * Unterminated: becomes `?` and consumes the rest (may hide literals).
     *
     * @return array{0: string, 1: string}
     */
    private function scanQuotedIdentifier(int $open, string $q): array {
        $j = $open + 1;
        while (true) {
            $k = strpos($this->s, $q, $j);
            if ($k === false) {
                $this->i = $this->n;
                return ['lit', '?'];
            }
            if ($this->at($k + 1) === $q) {
                $j = $k + 2;
                continue;
            }
            $this->i = $k + 1;
            if ($q === '"' && $this->doubleQuoteIsValue()) {
                return ['lit', '?'];
            }
            return ['qid', substr($this->s, $open, $k + 1 - $open)];
        }
    }

    /**
     * On MySQL without ANSI_QUOTES, "..." is a string literal. Heuristic: treat
     * "..." as a value (becomes `?`) when it follows a comparison (`=`, `<>`,
     * `!=`, `<`, `>`, `<=`, `>=`), `LIKE`, `ILIKE`, `THEN`, `ELSE`, or a
     * `(`/`,` inside an `IN (` list, and is not followed by `.` (so the
     * PostgreSQL form `"t"."id" = "u"."tid"` stays intact). Accepted side
     * effect: a comparison between unqualified columns such as `"a" = "b"`
     * becomes `"a" = ?` — less readable, but nothing leaks.
     *
     * Called with $this->i already past the closing quote.
     */
    private function doubleQuoteIsValue(): bool {
        if ($this->at($this->i) === '.') {
            return false;
        }
        return match ($this->prevType) {
            'op' => $this->prevUpper === '=' || $this->prevUpper === '<' || $this->prevUpper === '>',
            'word' => in_array($this->prevUpper, ['LIKE', 'ILIKE', 'THEN', 'ELSE'], true),
            'lp', 'comma' => $this->state === self::IN_LIST,
            default => false,
        };
    }

    /**
     * SQL Server [ident] copied unchanged. If the content does not look like an
     * identifier (e.g. the array subscript `arr[1]`), `[` becomes an operator
     * and the content keeps being tokenized. It also falls back to the normal
     * path when the content starts with a space or contains an expression
     * operator/punctuation (`arr[ 5]`, `arr[i + 1]`, `x[a=99]`), so inner
     * numbers are redacted. The search stops at the next `[`, quote, comma or
     * operator, so each byte is examined at most twice.
     *
     * @return array{0: string, 1: string}
     */
    private function scanBracket(int $open): array {
        $k = $open + 1 + strcspn($this->s, "]['\",=<>+-*/%!|&^~:;()", $open + 1);
        $first = $this->at($open + 1);
        if (
            $k < $this->n && $this->s[$k] === ']' && $k > $open + 1
            && !self::isDigit($first) && $first !== '.' && ord($first) > 32 && ord($first) !== 127
        ) {
            $this->i = $k + 1;
            return ['qid', substr($this->s, $open, $k + 1 - $open)];
        }
        $this->i = $open + 1;
        return ['op', '['];
    }

    /**
     * `$1` (PostgreSQL positional placeholder) is kept; `$$...$$` and
     * `$tag$...$tag$` become `?` (unterminated consumes the rest).
     *
     * @return array{0: string, 1: string}
     */
    private function scanDollar(int $open): array {
        $d = $this->at($open + 1);
        if (self::isDigit($d)) {
            $p = $open + 1 + strspn($this->s, '0123456789', $open + 1);
            $this->i = $p;
            return ['ph', substr($this->s, $open, $p - $open)];
        }
        $len = 0;
        if ($d !== '$' && self::isWordStart($d) && ord($d) < 0x80 && $d !== '@') {
            $len = strspn(
                $this->s,
                'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789_',
                $open + 1,
            );
        }
        if ($this->at($open + 1 + $len) === '$') {
            $tag = substr($this->s, $open, $len + 2);
            $end = strpos($this->s, $tag, $open + $len + 2);
            $this->i = $end === false ? $this->n : $end + strlen($tag);
            return ['lit', '?'];
        }
        $this->i = $open + 1;
        return ['op', '$'];
    }
}
