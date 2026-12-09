<?php

declare(strict_types=1);

namespace Mammu\Http;

use Exception;

/**
 * Controlled HTTP response termination inside managed runtimes and tests (never calls exit/die).
 */
class HttpResponseException extends Exception {
    /**
     * @param array<string, mixed> $payload
     */
    public function __construct(
        private readonly array $payload,
        private readonly int $status,
        private readonly ?Response $response = null,
    ) {
        $message = is_string($payload['message'] ?? null) ? $payload['message'] : 'HTTP response';
        parent::__construct($message, $status);
    }

    public function getResponse(): Response {
        return $this->response ?? Response::json($this->payload, $this->status);
    }

    /**
     * @return array<string, mixed>
     */
    public function getPayload(): array {
        return $this->payload;
    }

    public function getStatus(): int {
        return $this->status;
    }
}
