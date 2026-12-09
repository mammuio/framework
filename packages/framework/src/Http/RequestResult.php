<?php

declare(strict_types=1);

namespace Mammu\Http;

/**
 * Immutable result of an outbound HTTP request.
 */
final class RequestResult {
    public function __construct(
        public readonly int $code,
        public readonly ?string $contentType,
        public readonly float $timing,
        public readonly mixed $body,
    ) {
    }

    public function successful(): bool {
        return $this->code >= 200 && $this->code < 300;
    }
}
