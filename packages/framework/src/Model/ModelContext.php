<?php

declare(strict_types=1);

namespace Mammu\Model;

use Mammu\Database\ConnectionManager;
use Mammu\Database\Create;
use Mammu\Database\Delete;
use Mammu\Database\Read;
use Mammu\Database\Update;
use Mammu\Foundation\ConfigRepository;
use RuntimeException;

/**
 * Explicit runtime context for Model/QueryBuilder operations.
 * Avoids static/global PSF state and makes request-scope reset deterministic.
 */
final class ModelContext {
    private static ?self $current = null;

    public function __construct(
        public readonly ConfigRepository $config,
        public readonly ConnectionManager $connections,
        public readonly Read $read,
        public readonly Create $create,
        public readonly Update $update,
        public readonly Delete $delete,
    ) {
    }

    public static function fromConfig(ConfigRepository $config): self {
        $connections = new ConnectionManager($config);

        return new self(
            config: $config,
            connections: $connections,
            read: new Read($connections),
            create: new Create($connections),
            update: new Update($connections),
            delete: new Delete($connections),
        );
    }

    public static function setCurrent(?self $context): void {
        self::$current = $context;
    }

    public static function current(): self {
        if (self::$current === null) {
            throw new RuntimeException('ModelContext is not configured. Set ModelContext::setCurrent() or pass a context explicitly.');
        }

        return self::$current;
    }

    public function reset(): void {
        $this->connections->reset();
        MetadataCache::clear();
    }
}
