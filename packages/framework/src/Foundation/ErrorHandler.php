<?php

declare(strict_types=1);

namespace Mammu\Foundation;

use Throwable;

/**
 * Normalizes unhandled exceptions into safe structured payloads without terminating the process.
 */
final class ErrorHandler {
    /** @var callable(Throwable): void|null */
    private $logger;

    /**
     * @param callable(Throwable): void|null $logger
     */
    public function __construct(
        private readonly bool $debug = false,
        ?callable $logger = null,
    ) {
        $this->logger = $logger;
    }

    /**
     * @return array{status: int, payload: array<string, mixed>}
     */
    public function handle(Throwable $exception): array {
        $this->report($exception);

        $code = $exception->getCode();
        $status = is_int($code) && $code >= 400 && $code < 500 ? $code : 500;

        if ($status < 500) {
            $payload = ['message' => $exception->getMessage()];
            if ($this->debug) {
                $payload['code'] = $code;
                $payload['file'] = $exception->getFile();
                $payload['line'] = $exception->getLine();
            }

            return ['status' => $status, 'payload' => $payload];
        }

        if ($this->debug) {
            return [
                'status' => 500,
                'payload' => [
                    'message' => $exception->getMessage(),
                    'code' => $code,
                    'file' => $exception->getFile(),
                    'line' => $exception->getLine(),
                ],
            ];
        }

        return [
            'status' => 500,
            'payload' => ['message' => 'Internal server error'],
        ];
    }

    public function report(Throwable $exception): void {
        if ($this->logger !== null) {
            ($this->logger)($exception);

            return;
        }

        error_log(sprintf(
            '[Mammu] %s in %s:%d',
            $exception->getMessage(),
            $exception->getFile(),
            $exception->getLine(),
        ));
    }
}
