<?php

declare(strict_types=1);

namespace Mammu\Monitor;

/**
 * Weighted sampling for monitor events.
 *
 * Errors, exceptions and slow requests are always kept with weight 1. Normal
 * requests are sampled with probability p and, when kept, receive weight 1/p so
 * aggregates remain unbiased.
 */
final class Sampler {
    public function __construct(
        private readonly Config $config,
    ) {
    }

    /**
     * Returns the event weight, or null when the event must be dropped.
     *
     * @param float|null $rand           Value in [0, 1); random when null.
     * @param float       $maxExternalMs Highest external call duration in the request.
     */
    public function weight(
        int $status,
        float $durationMs,
        bool $hasException = false,
        float $maxQueryMs = 0.0,
        ?float $rand = null,
        float $maxExternalMs = 0.0,
    ): ?float {
        if (
            $status >= 500
            || $hasException
            || $durationMs >= (float) $this->config->get('slowMs.request')
            || $maxQueryMs >= (float) $this->config->get('slowMs.query')
            || ($maxExternalMs > 0.0 && $maxExternalMs >= (float) $this->config->get('slowMs.external'))
        ) {
            return 1.0;
        }

        return $this->normalWeight($rand);
    }

    /**
     * Same probability for every transport, without a synthetic HTTP status.
     */
    public function normalWeight(?float $rand = null): ?float {
        $p = $this->config->sampleNormal();

        if ($p <= 0.0) {
            return null;
        }

        $rand ??= mt_rand() / (mt_getrandmax() + 1);

        return $rand < $p ? 1.0 / $p : null;
    }
}
