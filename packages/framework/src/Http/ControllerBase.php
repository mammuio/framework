<?php

declare(strict_types=1);

namespace Mammu\Http;

use Mammu\Database\ConnectionManager;
use Mammu\Runtime\ResettableInterface;
use RuntimeException;
use Throwable;

class ControllerBase implements ResettableInterface {
    public ?string $method = null;
    /** @var array<string, mixed>|null */
    public ?array $data = null;
    public ?string $token = null;

    public function __construct(
        protected readonly ?ConnectionManager $connections = null,
    ) {
        $this->refreshRequest();
    }

    public function refreshRequest(): void {
        $method = $_SERVER['REQUEST_METHOD'] ?? null;
        $this->method = is_string($method) ? $method : null;
        $this->data = RequestParser::parseBody();
        $this->token = RequestParser::extractBearerToken();
    }

    public function isGet(): bool {
        return strtoupper((string) $this->method) === 'GET';
    }

    public function isPost(): bool {
        return strtoupper((string) $this->method) === 'POST';
    }

    public function isPut(): bool {
        return strtoupper((string) $this->method) === 'PUT';
    }

    public function isDelete(): bool {
        return strtoupper((string) $this->method) === 'DELETE';
    }

    protected function connectionManager(): ConnectionManager {
        if ($this->connections instanceof ConnectionManager) {
            return $this->connections;
        }

        throw new RuntimeException('ControllerBase requires a ConnectionManager instance. Inject it via constructor.');
    }

    public function initTransaction(string $database = 'default'): bool {
        return $this->connectionManager()->beginTransaction($database);
    }

    public function rollBackTransaction(string $database = 'default'): bool {
        return $this->connectionManager()->rollBack($database);
    }

    public function commitTransaction(string $database = 'default'): bool {
        return $this->connectionManager()->commit($database);
    }

    /**
     * @param callable(): mixed $action
     * @return mixed
     */
    public function runServiceTransaction(callable $action, string $database = 'default'): mixed {
        $connections = $this->connectionManager();
        $connections->beginTransaction($database);

        try {
            $result = $action();
        } catch (Throwable $exception) {
            if ($connections->inTransaction($database)) {
                $connections->rollBack($database);
            }

            throw $exception;
        }

        $statusCode = is_array($result) ? ($result[2] ?? null) : null;
        if (is_int($statusCode) && $statusCode >= 400) {
            if ($connections->inTransaction($database)) {
                $connections->rollBack($database);
            }
        } elseif ($connections->inTransaction($database)) {
            $connections->commit($database);
        }

        return $result;
    }

    public function reset(): void {
        $this->refreshRequest();
    }
}
