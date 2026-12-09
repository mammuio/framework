<?php

declare(strict_types=1);

namespace Mammu\Model;

use BadMethodCallException;
use Exception;
use InvalidArgumentException;

trait ModelTrait {
    public static function context(?ModelContext $context = null): ModelContext {
        return $context ?? ModelContext::current();
    }

    public static function find(?string $startWith = null, ?ModelContext $context = null): ModelQuery {
        return new ModelQuery(static::class, $startWith, $context);
    }

    /**
     * @param list<object> $instances
     */
    public static function createMany(array $instances, ?ModelContext $context = null): bool {
        if ($instances === []) {
            return true;
        }

        $ctx = self::context($context);
        $rows = array_map(static fn (object $instance): array => Model::serializeFields($instance, true, $ctx), $instances);

        $result = $ctx->create->batch(
            table: Model::getTable(static::class),
            rows: $rows,
            database: Model::getDatabase(static::class),
        );

        return $result > 0;
    }

    public static function col(string $prop, ?string $alias = null): string {
        if (MetadataCache::getColumnByProp(static::class, $prop) === false) {
            throw new InvalidArgumentException("'{$prop}' is not a mapped #[Column] property of " . static::class);
        }

        return ($alias ?? static::class) . '.' . $prop;
    }

    public static function findById(mixed $id, ?ModelContext $context = null): mixed {
        $primaryKeys = Model::getPrimaryKey(static::class, 'prop');
        if ($primaryKeys === []) {
            throw new Exception("No primary key found in class '" . static::class . "'.");
        }

        return (new ModelQuery(static::class, null, $context))
            ->andWhere([static::class . '.' . $primaryKeys[0] => $id])
            ->one();
    }

    /**
     * @param array<int, mixed> $value
     */
    public function __call(string $function, array $value): mixed {
        $func = strtolower(substr($function, 0, 3));
        $prop = lcfirst(substr($function, 3));

        if ($func === 'set') {
            $this->{$prop} = $value[0] ?? null;

            return $this;
        }

        if ($func === 'get') {
            return $this->{$prop} ?? null;
        }

        throw new BadMethodCallException("Method '" . $function . "' not found in " . static::class . '.');
    }

    public function hasError(): bool {
        return property_exists($this, 'error') && !empty($this->error);
    }
}
