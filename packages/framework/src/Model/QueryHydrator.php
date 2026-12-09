<?php

declare(strict_types=1);

namespace Mammu\Model;

use stdClass;

final class QueryHydrator {
    public function __construct(
        private readonly string $rootClass,
    ) {
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @param array<string, mixed> $query
     * @return object|array<mixed>|int|bool
     */
    public function hydrateResult(array $rows, array $query, int $rowCount): object|array|int|bool {
        if (($query['isCount'] ?? false) === true) {
            $first = $rows[0] ?? [];

            return isset($first['qtd']) ? (int) $first['qtd'] : 0;
        }

        if ($rowCount === 0) {
            return ($query['limit'] ?? null) === 1 ? false : [];
        }

        $joinsWithSelect = array_values(array_filter(
            $query['leftJoins'] ?? [],
            static fn (mixed $join): bool => is_array($join) && !empty($join['andSelect']),
        ));

        if ($joinsWithSelect !== []) {
            $rows = $this->hydrateWithJoinCollections($rows, $joinsWithSelect, ($query['asArray'] ?? false) === true);
        } else {
            foreach ($rows as &$item) {
                $item = ModelSerializer::serializeData($this->rootClass, $item, (bool) ($query['asArray'] ?? false), is_array($query['leftJoins'] ?? null) ? $query['leftJoins'] : []);
            }
            unset($item);
        }

        if ($rowCount === 1 && ($query['limit'] ?? null) === 1) {
            $first = $rows[0] ?? [];

            return ($query['asArray'] ?? false) === true && is_object($first) ? (array) $first : $first;
        }

        return $rows;
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @param list<array<string, mixed>> $joinsWithSelect
     * @return list<mixed>
     */
    private function hydrateWithJoinCollections(array $rows, array $joinsWithSelect, bool $asArray): array {
        $rootClass = $this->rootClass;
        $rootColumnsMap = MetadataCache::getColumnMap($rootClass);
        $rootColumns = array_values(array_filter($rootColumnsMap, static fn (mixed $value): bool => is_string($value)));

        $joinMeta = array_values(array_filter(array_map(static function (array $join): ?array {
            $relationClass = is_array($join['table'] ?? null) ? ($join['table'][0] ?? null) : ($join['table'] ?? null);
            $andSelect = $join['andSelect'] ?? null;
            if (!is_string($relationClass) || !class_exists($relationClass) || !is_string($andSelect) || $andSelect === '') {
                return null;
            }

            $columnsMap = MetadataCache::getColumnMap($relationClass);
            $columns = array_values(array_filter($columnsMap, static fn (mixed $value): bool => is_string($value)));

            return [
                'attr' => $andSelect,
                'parts' => explode('.', $andSelect),
                'prefix' => str_replace('.', '#', $andSelect) . '_',
                'relationClass' => $relationClass,
                'columns' => $columns,
                'columnToProp' => array_flip(array_filter($columnsMap, static fn (mixed $value): bool => is_string($value))),
            ];
        }, $joinsWithSelect)));

        if ($joinMeta === []) {
            return array_map(fn (array $row): mixed => ModelSerializer::serializeData($rootClass, $row, $asArray, []), $rows);
        }

        $grouped = [];
        $relationsSeen = [];

        foreach ($rows as $row) {
            $rootSignatureData = [];
            foreach ($rootColumns as $column) {
                $rootSignatureData[$column] = $row[$column] ?? null;
            }
            $signature = md5((string) json_encode($rootSignatureData));

            if (!isset($grouped[$signature])) {
                $rootEntity = ModelSerializer::serializeData($rootClass, $row, $asArray, []);
                if ($asArray && is_array($rootEntity)) {
                    foreach ($joinMeta as $meta) {
                        foreach ($meta['columns'] as $column) {
                            unset($rootEntity[$meta['prefix'] . $column]);
                        }
                    }
                }
                $grouped[$signature] = $rootEntity;

                foreach ($joinMeta as $meta) {
                    $this->setPathValue($grouped[$signature], $meta['parts'], []);
                }
            }

            foreach ($joinMeta as $meta) {
                $relationPayload = $this->extractRelationPayload($row, $meta);
                if ($relationPayload === null) {
                    continue;
                }

                $relationUniq = md5((string) json_encode($relationPayload['byProp']));
                $relationPath = implode('.', $meta['parts']);

                if (!isset($relationsSeen[$signature][$relationPath][$relationUniq])) {
                    $relationsSeen[$signature][$relationPath][$relationUniq] = true;
                    $itemToAppend = $asArray
                        ? $relationPayload['byProp']
                        : ModelSerializer::serializeData($meta['relationClass'], $relationPayload['byColumn'], false, []);
                    $this->appendPathListValue($grouped[$signature], $meta['parts'], $itemToAppend);
                }
            }
        }

        return array_values($grouped);
    }

    /**
     * @param array<string, mixed> $row
     * @param array{attr: string, parts: list<string>, prefix: string, relationClass: string, columns: list<string>, columnToProp: array<string, string>} $meta
     * @return array{byProp: array<string, mixed>, byColumn: array<string, mixed>}|null
     */
    private function extractRelationPayload(array $row, array $meta): ?array {
        $byProp = [];
        $byColumn = [];
        $hasValue = false;

        foreach ($meta['columns'] as $column) {
            $alias = $meta['prefix'] . $column;
            if (!array_key_exists($alias, $row)) {
                continue;
            }
            $value = $row[$alias];
            if ($value !== null) {
                $hasValue = true;
            }
            $prop = $meta['columnToProp'][$column] ?? $column;
            $byProp[$prop] = $value;
            $byColumn[$column] = $value;
        }

        if (!$hasValue) {
            return null;
        }

        return ['byProp' => $byProp, 'byColumn' => $byColumn];
    }

    /**
     * @param list<string> $parts
     */
    private function setPathValue(mixed &$target, array $parts, mixed $value): void {
        $this->traverseNestedPath($target, $parts, static function (mixed &$leaf, string $key, bool $isArray) use ($value): void {
            if ($isArray) {
                $leaf[$key] = $value;
            } else {
                $leaf->{$key} = $value;
            }
        });
    }

    /**
     * @param list<string> $parts
     */
    private function appendPathListValue(mixed &$target, array $parts, mixed $value): void {
        $this->traverseNestedPath($target, $parts, static function (mixed &$leaf, string $key, bool $isArray) use ($value): void {
            if ($isArray) {
                if (!isset($leaf[$key]) || !is_array($leaf[$key])) {
                    $leaf[$key] = [];
                }
                $leaf[$key][] = $value;
            } else {
                if (!isset($leaf->{$key}) || !is_array($leaf->{$key})) {
                    $leaf->{$key} = [];
                }
                $leaf->{$key}[] = $value;
            }
        });
    }

    /**
     * @param list<string> $parts
     * @param callable(mixed, string, bool): void $operation
     */
    private function traverseNestedPath(mixed &$target, array $parts, callable $operation): void {
        if ($parts === []) {
            return;
        }

        $isArray = is_array($target);
        $last = count($parts) - 1;

        if ($isArray) {
            $current = &$target;
            foreach ($parts as $index => $part) {
                if ($index === $last) {
                    $operation($current, $part, true);

                    return;
                }
                if (!isset($current[$part]) || !is_array($current[$part])) {
                    $current[$part] = [];
                }
                $current = &$current[$part];
            }

            return;
        }

        if (!is_object($target)) {
            $target = new stdClass();
        }
        $current = $target;
        foreach ($parts as $index => $part) {
            if ($index === $last) {
                $operation($current, $part, false);

                return;
            }
            if (!isset($current->{$part}) || !is_object($current->{$part})) {
                $current->{$part} = new stdClass();
            }
            $current = $current->{$part};
        }
    }
}
