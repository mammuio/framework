<?php

declare(strict_types=1);

namespace Mammu\Model;

use ReflectionAttribute;
use ReflectionClass;
use ReflectionProperty;

final class ModelHydrator {
    /**
     * @param list<ReflectionAttribute<object>> $attributes
     * @return list<ReflectionAttribute<object>>
     */
    private static function findAttributeByType(array $attributes, string $type): array {
        return MetadataCache::findAttributeByType($attributes, $type);
    }

    public static function getPropByColumn(string $class, string $column): string|false {
        return MetadataCache::getPropByColumn($class, $column);
    }

    /**
     * @param string|list<string>|null $prop
     * @return string|list<string|null>|array<string, string|null>|false
     */
    public static function getColumnByProp(string $class, string|array|null $prop = null): string|array|false {
        if (is_string($prop)) {
            $column = MetadataCache::getColumnByProp($class, $prop);

            return is_string($column) ? $column : false;
        }

        $refClass = new ReflectionClass($class);
        $properties = $refClass->getProperties();
        if (is_array($prop) && $prop !== []) {
            $properties = array_values(array_filter($properties, static fn (ReflectionProperty $item): bool => in_array($item->getName(), $prop, true)));
        }

        $columns = [];
        foreach ($properties as $property) {
            $column = self::findAttributeByType($property->getAttributes(), 'Column');
            if ($column === []) {
                continue;
            }
            $args = $column[0]->getArguments();
            $columnName = $args[0] ?? $args['name'] ?? null;
            if (is_string($columnName)) {
                $columns[] = $columnName;
            }
        }

        return $columns;
    }

    public static function propIsEnum(string $class, string $property): mixed {
        foreach ((new ReflectionClass($class))->getProperties() as $prop) {
            if ($prop->getName() !== $property) {
                continue;
            }
            $enum = self::findAttributeByType($prop->getAttributes(), 'Enum');
            if ($enum === []) {
                return false;
            }
            $args = $enum[0]->getArguments();

            return $args[0] ?? $args['enumClass'] ?? null;
        }

        return false;
    }
}
