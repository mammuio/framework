<?php

declare(strict_types=1);

namespace Mammu\Scheduler;

use Cron\CronExpression;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use LogicException;

/**
 * Immutable schedule. Intervals use UTC seconds; cron uses the parser's local calendar.
 */
final class Schedule {
    private function __construct(
        public readonly string $kind,
        public readonly string $timezone,
        public readonly ?string $expression = null,
        public readonly ?int $anchor = null,
        public readonly ?int $seconds = null,
    ) {
    }

    public static function cron(string $expression, string $timezone = 'UTC'): self {
        new DateTimeZone($timezone);
        if (!class_exists(CronExpression::class)) {
            throw new LogicException('Scheduler cron requires dragonmantank/cron-expression.');
        }

        $parts = preg_split('/\s+/', trim($expression));
        if (!str_starts_with($expression, '@') && ($parts === false || count($parts) !== 5)) {
            throw new InvalidArgumentException('Cron requires five fields (no seconds/year).');
        }
        new CronExpression($expression);

        return new self('cron', $timezone, $expression);
    }

    public static function once(DateTimeImmutable $at): self {
        self::wholeSecond($at);

        return new self('once', $at->getTimezone()->getName(), anchor: $at->getTimestamp());
    }

    public static function every(int $seconds, DateTimeImmutable $anchor): self {
        self::wholeSecond($anchor);
        if ($seconds < 1 || $seconds > 31536000) {
            throw new InvalidArgumentException('Interval requires 1 to 31536000 seconds.');
        }

        return new self('interval', 'UTC', anchor: $anchor->getTimestamp(), seconds: $seconds);
    }

    /**
     * Next instant strictly after $after.
     */
    public function next(DateTimeImmutable $after): ?DateTimeImmutable {
        $ts = $after->getTimestamp();
        if ($this->kind === 'once') {
            return $this->anchor !== null && $this->anchor > $ts ? self::at($this->anchor) : null;
        }
        if ($this->kind === 'interval' && $this->anchor !== null && $this->seconds !== null) {
            $next = $ts < $this->anchor
                ? $this->anchor
                : $this->anchor + (intdiv($ts - $this->anchor, $this->seconds) + 1) * $this->seconds;

            return self::at($next);
        }

        $cron = new CronExpression((string) $this->expression);

        return DateTimeImmutable::createFromMutable(
            $cron->getNextRunDate($after, 0, false, $this->timezone),
        )->setTimezone(new DateTimeZone('UTC'));
    }

    /**
     * Last instant <= $until; used by coalesce without enumerating a huge backlog.
     */
    public function previous(DateTimeImmutable $until): ?DateTimeImmutable {
        $ts = $until->getTimestamp();
        if ($this->kind === 'once') {
            return $this->anchor !== null && $this->anchor <= $ts ? self::at($this->anchor) : null;
        }
        if ($this->kind === 'interval' && $this->anchor !== null && $this->seconds !== null) {
            return $ts < $this->anchor
                ? null
                : self::at($this->anchor + intdiv($ts - $this->anchor, $this->seconds) * $this->seconds);
        }

        $cron = new CronExpression((string) $this->expression);

        return DateTimeImmutable::createFromMutable(
            $cron->getPreviousRunDate($until, 0, true, $this->timezone),
        )->setTimezone(new DateTimeZone('UTC'));
    }

    public static function at(int $timestamp): DateTimeImmutable {
        return (new DateTimeImmutable('@' . $timestamp))->setTimezone(new DateTimeZone('UTC'));
    }

    private static function wholeSecond(DateTimeImmutable $at): void {
        if ($at->format('u') !== '000000') {
            throw new InvalidArgumentException('Schedule requires whole-second precision.');
        }
    }
}
