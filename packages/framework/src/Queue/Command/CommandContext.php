<?php

declare(strict_types=1);

namespace Mammu\Queue\Command;

use Closure;
use InvalidArgumentException;
use LogicException;
use Mammu\Foundation\ConfigRepository;
use Mammu\Queue\Config;
use Mammu\Queue\Connection;
use Mammu\Queue\Store;
use Mammu\Queue\Stores;
use PDO;

/** Application-scoped configuration; operational connections are opened per invocation. */
final class CommandContext {
    /** @param null|Closure(array<string, mixed>, array<string, mixed>): Store $storeFactory */
    public function __construct(
        private readonly ConfigRepository $repository,
        private readonly ?Closure $storeFactory = null,
    ) {
    }

    /** @return array<string, mixed> */
    public function config(): array {
        return Config::fromRepository($this->repository, false);
    }

    /** @return array<string, mixed> */
    public function durableConfig(): array {
        $config = Config::fromRepository($this->repository);
        if ($config['driver'] === 'sync') {
            throw new LogicException('Operation requires an enabled mysql or redis Queue.');
        }
        return $config;
    }

    /** @return array<string, mixed> */
    public function databases(): array {
        $databases = $this->repository->get('db', []);
        if (!is_array($databases)) {
            throw new InvalidArgumentException('db must be an array.');
        }
        return $databases;
    }

    public function store(): Store {
        $config = $this->durableConfig();
        $databases = $this->databases();
        return $this->storeFactory === null
            ? Stores::open($config, $databases)
            : ($this->storeFactory)($config, $databases);
    }

    public function source(string $database): PDO {
        $config = $this->databases()[$database] ?? null;
        if (!is_array($config)) {
            throw new InvalidArgumentException('Source database is not configured.');
        }
        return Connection::open($config);
    }
}
