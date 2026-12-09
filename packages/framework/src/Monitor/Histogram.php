<?php

declare(strict_types=1);

namespace Mammu\Monitor;

/**
 * Latency histogram with fixed buckets.
 *
 * Bucket i covers [EDGES[i-1], EDGES[i]); bucket 0 starts at 0 and the last
 * one (index 9) is open: [5000, ∞). Pure helper, no database; never throws.
 */
final class Histogram {
    /** Bucket edges in ms (part of the rollups contract). */
    public const EDGES = [10, 25, 50, 100, 250, 500, 1000, 2500, 5000];

    /** Number of buckets (edges + 1 = 10). */
    public static function bucketCount(): int {
        return count(self::EDGES) + 1;
    }

    /** Bucket index of a duration in ms (NaN/negative → 0; >= 5000 → 9). */
    public static function bucketIndex(float $ms): int {
        if (is_nan($ms) || $ms < 0) {
            return 0;
        }
        foreach (self::EDGES as $i => $edge) {
            if ($ms < $edge) {
                return $i;
            }
        }
        return count(self::EDGES);
    }

    /**
     * Zeroed histogram.
     *
     * @return list<float>
     */
    public static function empty(): array {
        return array_fill(0, self::bucketCount(), 0.0);
    }

    /**
     * Adds position by position; wrong lengths are padded with 0.
     *
     * @param array<array-key, mixed> $a
     * @param array<array-key, mixed> $b
     * @return list<float>
     */
    public static function merge(array $a, array $b): array {
        $a = array_values($a);
        $b = array_values($b);
        $out = [];
        for ($i = 0, $n = self::bucketCount(); $i < $n; $i++) {
            $out[] = self::num($a[$i] ?? 0) + self::num($b[$i] ?? 0);
        }
        return $out;
    }

    /**
     * JSON (list of 10 floats) for the `histogram` column; non-finite values become 0.
     *
     * @param array<array-key, mixed> $counts
     */
    public static function encode(array $counts): string {
        $vals = [];
        foreach (self::merge($counts, []) as $v) {
            $vals[] = is_finite($v) ? $v : 0.0;
        }
        return json_encode($vals, JSON_PRESERVE_ZERO_FRACTION) ?: json_encode(self::empty(), JSON_PRESERVE_ZERO_FRACTION);
    }

    /**
     * Reads the JSON from the `histogram` column.
     *
     * @return list<float> Strict: any irregularity returns empty().
     */
    public static function decode(?string $json): array {
        if ($json === null || $json === '') {
            return self::empty();
        }
        $data = json_decode($json, true);
        if (!is_array($data) || !array_is_list($data) || count($data) !== self::bucketCount()) {
            return self::empty();
        }
        $out = [];
        foreach ($data as $v) {
            if (!(is_int($v) || is_float($v)) || !is_finite($v) || $v < 0) {
                return self::empty();
            }
            $out[] = (float) $v;
        }
        return $out;
    }

    /**
     * Percentile estimated by linear interpolation inside the bucket.
     *
     * In the open bucket, $maxMs < 5000 (inconsistent data) is ignored and
     * 5000.0 is returned; for the other buckets the result is capped at $maxMs.
     *
     * @param array<array-key, mixed> $counts
     * @param float      $p     percentile from 0 to 100
     * @param float|null $maxMs maximum observed in the period (ceiling of the open bucket)
     * @return float estimated ms; 0.0 for an empty histogram
     */
    public static function percentile(array $counts, float $p, ?float $maxMs = null): float {
        $counts = self::merge($counts, []);
        $total = 0.0;
        foreach ($counts as $i => $c) {
            $counts[$i] = (is_finite($c) && $c > 0) ? $c : 0.0;
            $total += $counts[$i];
        }
        if ($total <= 0.0) {
            return 0.0;
        }
        $p = is_nan($p) ? 0.0 : max(0.0, min(100.0, $p));
        $rank = $p / 100.0 * $total;
        $last = self::bucketCount() - 1;
        $maxOk = $maxMs !== null && is_finite($maxMs);

        $cum = 0.0;
        $result = 0.0;
        $lastHit = 0;
        foreach ($counts as $i => $c) {
            if ($c <= 0.0) {
                continue;
            }
            $lo = $i === 0 ? 0.0 : (float) self::EDGES[$i - 1];
            if ($i === $last) {
                $hi = ($maxOk && $maxMs >= $lo) ? $maxMs : $lo;
            } else {
                $hi = (float) self::EDGES[$i];
            }
            $lastHit = $i;
            $result = $lo;
            if ($cum + $c >= $rank) {
                $frac = max(0.0, min(1.0, ($rank - $cum) / $c));
                $result = $lo + $frac * ($hi - $lo);
                break;
            }
            $cum += $c;
            $result = $hi;
        }

        // The $maxMs cap only applies outside the open bucket (which already uses it as a ceiling).
        if ($maxOk && $lastHit < $last) {
            $result = min($result, $maxMs);
        }
        return $result;
    }

    private static function num(mixed $v): float {
        return (is_int($v) || is_float($v)) && is_finite($v) ? (float) $v : 0.0;
    }
}
