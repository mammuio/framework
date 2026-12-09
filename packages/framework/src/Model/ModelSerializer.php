<?php

declare(strict_types=1);

namespace Mammu\Model;

use DateTimeImmutable;
use Mammu\Support\Uuid;
use ReflectionClass;
use RuntimeException;

final class ModelSerializer {
    /**
     * @return array<string, mixed>
     */
    public static function serializeFields(object $object, bool $removePrimarys = false, ?ModelContext $context = null): array {
        $class = $object::class;
        $fields = [];

        foreach ((new ReflectionClass($class))->getProperties() as $property) {
            $attributes = $property->getAttributes();
            $columnAttr = MetadataCache::findAttributeByType($attributes, 'Column');
            if ($columnAttr === []) {
                continue;
            }

            $args = $columnAttr[0]->getArguments();
            $column = $args[0] ?? $args['name'] ?? $property->getName();
            $column = is_string($column) && $column !== '' ? $column : $property->getName();

            if ($removePrimarys && MetadataCache::findAttributeByType($attributes, 'PrimaryKey') !== []) {
                continue;
            }

            $propName = $property->getName();
            $value = $property->isInitialized($object) ? $property->getValue($object) : null;

            $typeValue = MetadataCache::getColumnType($class, $propName);
            $standardAttr = MetadataCache::findAttributeByType($attributes, 'Standard');
            $standardValue = MetadataCache::getDefaultValue($class, $propName);

            $isEmpty = $value === null || $value === '';

            if ($standardAttr !== [] && $isEmpty) {
                $value = self::normalizeStandardValue($standardValue);
                $property->setValue($object, $value);
                $fields[$column] = $value;
                $isEmpty = $value === null || $value === '';
            }

            $createdAttr = MetadataCache::findAttributeByType($attributes, 'ColumnCreatedDate');
            if ($createdAttr !== [] && $isEmpty) {
                $value = in_array($typeValue, ['timestamp', 'bigint'], true) ? time() : date('Y-m-d H:i:s');
                $property->setValue($object, $value);
                $fields[$column] = $value;
            }

            $updatedAttr = MetadataCache::findAttributeByType($attributes, 'ColumnUpdatedDate');
            if ($updatedAttr !== [] && $isEmpty) {
                $value = in_array($typeValue, ['timestamp', 'bigint'], true) ? time() : date('Y-m-d H:i:s');
                $property->setValue($object, $value);
                $fields[$column] = $value;
            }

            $nullable = MetadataCache::isNullable($class, $propName);
            if ($nullable === false && ($value === null || $value === '')) {
                throw new RuntimeException(sprintf("Field '%s' cannot be null", $propName));
            }

            if ($value !== null && $value !== '') {
                $fields[$column] = $value;
            } elseif (array_key_exists($column, $fields)) {
                continue;
            } elseif ($nullable) {
                // nullable empty values are omitted unless explicitly set by standard/created/updated
            }
        }

        return $fields;
    }

    private static function normalizeStandardValue(mixed $value): mixed {
        if ($value === null) {
            return null;
        }

        if (is_numeric($value)) {
            return $value;
        }

        if (is_object($value) && property_exists($value, 'value')) {
            return $value->value;
        }

        if (is_string($value)) {
            $upper = strtoupper($value);
            if ($upper === 'NOW()') {
                return (new DateTimeImmutable())->format('Y-m-d H:i:s');
            }
            if ($upper === 'UUIDV4') {
                return Uuid::v4();
            }
            if ($upper === 'UUIDV7' || $upper === 'UUID') {
                return Uuid::generate();
            }
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $data
     * @param list<array<string, mixed>> $joins
     * @return object|array<string, mixed>
     */
    public static function serializeData(string $class, array $data, bool $asArray = false, array $joins = []): object|array {
        if ($asArray) {
            $response = [];

            foreach (array_keys($data) as $key) {
                $keyString = (string) $key;
                $mappedProp = MetadataCache::getPropByColumn($class, $keyString);
                if ($mappedProp !== false) {
                    $response[$mappedProp] = $data[$key];
                    continue;
                }

                $matchedJoin = false;
                foreach ($joins as $join) {
                    $andSelect = $join['andSelect'] ?? null;
                    if (!is_string($andSelect) || $andSelect === '') {
                        continue;
                    }

                    $prefix = str_replace('.', '#', $andSelect) . '_';
                    if (str_starts_with((string) $key, $prefix)) {
                        $relationClass = is_array($join['table']) ? ($join['table'][0] ?? null) : ($join['table'] ?? null);
                        if (!is_string($relationClass) || !class_exists($relationClass)) {
                            continue;
                        }
                        $column = substr((string) $key, strlen($prefix));
                        $prop = MetadataCache::getPropByColumn($relationClass, $column);
                        if ($prop !== false) {
                            $response[$andSelect][$prop] = $data[$key];
                            $matchedJoin = true;
                            break;
                        }
                    }
                }

                if (!$matchedJoin) {
                    $response[(string) $key] = $data[$key];
                }
            }

            return $response;
        }

        $response = new $class();

        foreach (MetadataCache::getPropertyPlan($class) as $property) {
            $propName = $property['prop'];
            if ($property['hasColumn']) {
                $columnName = $property['column'] ?? '';
                if ($columnName !== '' && array_key_exists($columnName, $data)) {
                    $response->{$propName} = $data[$columnName];
                } elseif (!property_exists($response, $propName) || !isset($response->{$propName})) {
                    $response->{$propName} = null;
                }
                continue;
            }

            foreach ($joins as $join) {
                $andSelect = $join['andSelect'] ?? null;
                if (!is_string($andSelect) || $andSelect !== $propName) {
                    continue;
                }
                $relationClass = is_array($join['table']) ? ($join['table'][0] ?? null) : ($join['table'] ?? null);
                if (!is_string($relationClass) || !class_exists($relationClass)) {
                    continue;
                }
                if (!isset($response->{$andSelect}) || !is_object($response->{$andSelect})) {
                    $response->{$andSelect} = new $relationClass();
                }
                $prefix = str_replace('.', '#', $andSelect) . '_';
                foreach ($data as $key => $value) {
                    if (!str_starts_with((string) $key, $prefix)) {
                        continue;
                    }
                    $column = substr((string) $key, strlen($prefix));
                    $relationProp = MetadataCache::getPropByColumn($relationClass, $column);
                    if ($relationProp !== false) {
                        $response->{$andSelect}->{$relationProp} = $value;
                    }
                }
            }

            if (array_key_exists($propName, $data) && !$property['static']) {
                $response->{$propName} = $data[$propName];
            }
        }

        return $response;
    }
}
