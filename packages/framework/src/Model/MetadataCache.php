<?php

declare(strict_types=1);

namespace Mammu\Model;

use ReflectionAttribute;
use ReflectionClass;
use ReflectionException;
use ReflectionProperty;

/**
 * Caches model metadata per PHP process/request and optionally in APCu.
 */
final class MetadataCache {
    /** @var array<string, array<string, mixed>> */
    private static array $cache = [];

    /** @var array<string, string> */
    private static array $classVersions = [];

    private static function apcuEnabled(): bool {
        return extension_loaded('apcu')
            && function_exists('apcu_enabled')
            && function_exists('apcu_fetch')
            && function_exists('apcu_store')
            && apcu_enabled();
    }

    private static function apcuKey(string $class, string $key): string {
        if (!isset(self::$classVersions[$class])) {
            $file = class_exists($class) ? (new ReflectionClass($class))->getFileName() : false;
            self::$classVersions[$class] = $file !== false ? (string) @filemtime($file) : '0';
        }

        return 'projectx_meta_' . md5($class . '|' . self::$classVersions[$class]) . '_' . $key;
    }

    /**
     * @param list<ReflectionAttribute<object>> $attributes
     * @return list<ReflectionAttribute<object>>
     */
    public static function findAttributeByType(array $attributes, string $type): array {
        return array_values(array_filter($attributes, static function (ReflectionAttribute $attribute) use ($type): bool {
            $className = $attribute->getName();

            return substr_compare($className, $type, -strlen($type)) === 0 || $className === $type;
        }));
    }

    private static function fetch(string $class, string $key, callable $producer): mixed {
        if (isset(self::$cache[$class]) && array_key_exists($key, self::$cache[$class])) {
            return self::$cache[$class][$key];
        }

        $apcu = self::apcuEnabled();
        $apcuKey = $apcu ? self::apcuKey($class, $key) : '';

        if ($apcu) {
            $success = false;
            $value = apcu_fetch($apcuKey, $success);
            if ($success === true) {
                return self::$cache[$class][$key] = $value;
            }
        }

        $value = $producer();
        self::$cache[$class][$key] = $value;

        if ($apcu) {
            apcu_store($apcuKey, $value, 3600);
        }

        return $value;
    }

    public static function getTable(string $class): string {
        return self::fetch($class, 'table', static fn (): string => Model::getTable($class));
    }

    /**
     * @return array<string, string|null>|string|false
     */
    public static function getColumnByProp(string $class, ?string $prop = null): array|string|false {
        $all = self::getColumnMap($class);

        if ($prop === null) {
            return $all;
        }

        return $all[$prop] ?? false;
    }

    /**
     * @return list<array{prop: string, hasColumn: bool, column: ?string, static: bool}>
     */
    public static function getPropertyPlan(string $class): array {
        /** @var list<array{prop: string, hasColumn: bool, column: ?string, static: bool}> $plan */
        $plan = self::fetch($class, 'property_plan', static function () use ($class): array {
            $plan = [];
            foreach ((new ReflectionClass($class))->getProperties() as $property) {
                $column = self::findAttributeByType($property->getAttributes(), 'Column');
                $columnName = null;
                if ($column !== []) {
                    $args = $column[0]->getArguments();
                    $columnName = $args[0] ?? $args['name'] ?? null;
                    $columnName = is_string($columnName) ? $columnName : null;
                }

                $plan[] = [
                    'prop' => $property->getName(),
                    'hasColumn' => $column !== [],
                    'column' => $columnName,
                    'static' => $property->isStatic(),
                ];
            }

            return $plan;
        });

        return $plan;
    }

    public static function getPropByColumn(string $class, string $column): string|false {
        /** @var array<string, string> $reverse */
        $reverse = self::fetch($class, 'column_to_prop', static function () use ($class): array {
            $map = [];
            foreach (self::getPropertyPlan($class) as $entry) {
                if ($entry['column'] !== null && !isset($map[$entry['column']])) {
                    $map[$entry['column']] = $entry['prop'];
                }
            }

            return $map;
        });

        return $reverse[$column] ?? false;
    }

    /**
     * @return array<string, string|null>
     */
    public static function getColumnMap(string $class): array {
        /** @var array<string, string|null> $map */
        $map = self::fetch($class, 'columns_all', static function () use ($class): array {
            $columns = [];
            foreach (self::getPropertyPlan($class) as $entry) {
                if ($entry['hasColumn']) {
                    $columns[$entry['prop']] = $entry['column'];
                }
            }

            return $columns;
        });

        return $map;
    }

    /**
     * @return list<string>
     */
    public static function getPrimaryKey(string $class): array {
        /** @var list<string> $primary */
        $primary = self::fetch($class, 'primary_key', static function () use ($class): array {
            $primary = [];

            foreach ((new ReflectionClass($class))->getProperties() as $property) {
                $isPrimary = self::findAttributeByType($property->getAttributes(), 'PrimaryKey');
                if ($isPrimary !== []) {
                    $column = self::getColumnByProp($class, $property->getName());
                    $primary[] = is_string($column) && $column !== '' ? $column : $property->getName();
                }
            }

            return $primary;
        });

        return $primary;
    }

    /**
     * @return list<string>
     */
    public static function getPrimaryKeyProperties(string $class): array {
        /** @var list<string> $primary */
        $primary = self::fetch($class, 'primary_key_props', static function () use ($class): array {
            $primary = [];

            foreach ((new ReflectionClass($class))->getProperties() as $property) {
                $isPrimary = self::findAttributeByType($property->getAttributes(), 'PrimaryKey');
                if ($isPrimary !== []) {
                    $primary[] = $property->getName();
                }
            }

            return $primary;
        });

        return $primary;
    }

    /**
     * Returns primary-key properties that are auto-generated by the database.
     *
     * A property is considered generated only when it carries the
     * `#[Generated]` attribute.  Properties without it are treated as
     * user-supplied and must be included in INSERT payloads.
     *
     * @return list<string>
     */
    public static function getGeneratedPrimaryKeyProperties(string $class): array {
        /** @var list<string> $generated */
        $generated = self::fetch($class, 'generated_primary_key_props', static function () use ($class): array {
            $generated = [];

            foreach ((new ReflectionClass($class))->getProperties() as $property) {
                $isPrimary = self::findAttributeByType($property->getAttributes(), 'PrimaryKey');
                if ($isPrimary === []) {
                    continue;
                }

                $isGenerated = self::findAttributeByType($property->getAttributes(), 'Generated');
                if ($isGenerated !== []) {
                    $generated[] = $property->getName();
                }
            }

            return $generated;
        });

        return $generated;
    }

    public static function getSoftDeleteProp(string $class): ?string {
        /** @var string|null $prop */
        $prop = self::fetch($class, 'soft_delete_prop', static function () use ($class): ?string {
            foreach ((new ReflectionClass($class))->getProperties() as $property) {
                if (self::findAttributeByType($property->getAttributes(), 'ColumnDeletedDate') !== []) {
                    return $property->getName();
                }
            }

            return null;
        });

        return $prop;
    }

    public static function getDatabase(string $class): string {
        /** @var string $database */
        $database = self::fetch($class, 'database', static fn (): string => Model::getDatabase($class));

        return $database;
    }

    public static function getColumnType(string $class, string $prop): ?string {
        /** @var string|null $type */
        $type = self::fetch($class, 'col_type_' . $prop, static function () use ($class, $prop): ?string {
            try {
                $reflectionProp = new ReflectionProperty($class, $prop);
            } catch (ReflectionException) {
                return null;
            }

            $typeAttribute = self::findAttributeByType($reflectionProp->getAttributes(), 'Type');
            if ($typeAttribute !== []) {
                $args = $typeAttribute[0]->getArguments();

                return $args[0] ?? $args['type'] ?? null;
            }

            $columnAttribute = self::findAttributeByType($reflectionProp->getAttributes(), 'Column');
            if ($columnAttribute !== []) {
                $instance = $columnAttribute[0]->newInstance();
                $columnType = $instance->type ?? null;

                return is_string($columnType) ? $columnType : null;
            }

            return null;
        });

        return $type;
    }

    public static function getDefaultValue(string $class, string $prop): mixed {
        return self::fetch($class, 'default_' . $prop, static function () use ($class, $prop): mixed {
            try {
                $reflectionProp = new ReflectionProperty($class, $prop);
            } catch (ReflectionException) {
                return null;
            }

            $standardAttribute = self::findAttributeByType($reflectionProp->getAttributes(), 'Standard');
            if ($standardAttribute === []) {
                return null;
            }

            $args = $standardAttribute[0]->getArguments();

            return $args[0] ?? $args['value'] ?? null;
        });
    }

    public static function isNullable(string $class, string $prop): bool {
        /** @var bool $nullable */
        $nullable = self::fetch($class, 'nullable_' . $prop, static function () use ($class, $prop): bool {
            try {
                $reflectionProp = new ReflectionProperty($class, $prop);
            } catch (ReflectionException) {
                return true;
            }

            $nullableAttribute = self::findAttributeByType($reflectionProp->getAttributes(), 'Nullable');
            if ($nullableAttribute === []) {
                return true;
            }

            $args = $nullableAttribute[0]->getArguments();
            $value = $args[0] ?? $args['nullable'] ?? true;

            return (bool) $value;
        });

        return $nullable;
    }

    public static function getEnumClass(string $class, string $prop): ?string {
        /** @var string|null $enumClass */
        $enumClass = self::fetch($class, 'enum_' . $prop, static function () use ($class, $prop): ?string {
            try {
                $reflectionProp = new ReflectionProperty($class, $prop);
            } catch (ReflectionException) {
                return null;
            }

            $enumAttribute = self::findAttributeByType($reflectionProp->getAttributes(), 'Enum');
            if ($enumAttribute === []) {
                return null;
            }

            $args = $enumAttribute[0]->getArguments();

            return $args[0] ?? $args['enumClass'] ?? null;
        });

        return $enumClass;
    }

    public static function hasAttribute(string $class, string $prop, string $attributeType): bool {
        /** @var bool $has */
        $has = self::fetch($class, 'has_' . $attributeType . '_' . $prop, static function () use ($class, $prop, $attributeType): bool {
            try {
                $reflectionProp = new ReflectionProperty($class, $prop);
            } catch (ReflectionException) {
                return false;
            }

            return self::findAttributeByType($reflectionProp->getAttributes(), $attributeType) !== [];
        });

        return $has;
    }

    public static function clear(): void {
        self::$cache = [];
        self::$classVersions = [];
    }

    /**
     * Compatibility entry point: clears the in-process cache for one class or all classes,
     * and removes the corresponding APCu entries when that extension is available.
     */
    public static function clearCache(?string $class = null): void {
        if ($class === null) {
            $apcu = self::apcuEnabled();
            if ($apcu) {
                foreach (self::$cache as $cachedClass => $keys) {
                    foreach (array_keys($keys) as $key) {
                        apcu_delete(self::apcuKey((string) $cachedClass, (string) $key));
                    }
                }
            }

            self::clear();

            return;
        }

        if (self::apcuEnabled()) {
            foreach (array_keys(self::$cache[$class] ?? []) as $key) {
                apcu_delete(self::apcuKey($class, (string) $key));
            }
        }

        unset(self::$cache[$class], self::$classVersions[$class]);
    }
}
