<?php

declare(strict_types=1);

namespace Mammu\Model;

use InvalidArgumentException;
use RuntimeException;

final class ReferenceResolver {
    /** @var list<string> */
    private const SQL_WORDS = [
        'AND', 'OR', 'NOT', 'IN', 'IS', 'NULL', 'LIKE', 'BETWEEN', 'EXISTS', 'CASE', 'WHEN', 'THEN',
        'ELSE', 'END', 'AS', 'ON', 'ASC', 'DESC', 'TRUE', 'FALSE', 'SELECT', 'FROM', 'WHERE', 'JOIN',
        'LEFT', 'RIGHT', 'INNER', 'OUTER', 'USING', 'GROUP', 'ORDER', 'BY', 'HAVING', 'LIMIT', 'OFFSET',
        'UNION', 'ALL', 'ANY', 'SOME', 'DISTINCT', 'INTERVAL', 'DIV', 'MOD', 'XOR', 'REGEXP', 'RLIKE',
        'COLLATE', 'ESCAPE', 'CAST', 'CONVERT', 'DEFAULT', 'CURRENT_DATE', 'CURRENT_TIME', 'CURRENT_TIMESTAMP',
    ];

    /**
     * @var list<array{class: ?string, table: string, alias: ?string}>
     */
    private array $entities = [];

    private bool $strict;

    public function __construct(string $rootClass, bool $strict = false) {
        $this->strict = $strict;
        $this->entities = [['class' => $rootClass, 'table' => MetadataCache::getTable($rootClass), 'alias' => null]];
    }

    public function setStrict(bool $strict): void {
        $this->strict = $strict;
    }

    public function isStrict(): bool {
        return $this->strict;
    }

    public function setRootAlias(?string $alias): void {
        $this->entities[0]['alias'] = $alias === null ? null : self::assertAlias($alias);
    }

    public function register(string $classOrTable, ?string $alias = null): void {
        $class = ltrim($classOrTable, '\\');
        $table = self::tableOf($class);

        $this->entities[] = [
            'class' => $table !== null ? $class : null,
            'table' => $table ?? $classOrTable,
            'alias' => $alias === null ? null : self::assertAlias($alias),
        ];
    }

    public static function assertAlias(string $alias): string {
        if (!preg_match('/^[A-Za-z_]\w*$/', $alias)) {
            throw new InvalidArgumentException("Invalid alias: '{$alias}' (use letters, numbers and _)");
        }

        return $alias;
    }

    private static function tableOf(string $class): ?string {
        if (!class_exists($class)) {
            return null;
        }

        try {
            $table = Model::getTable($class);
        } catch (RuntimeException) {
            return null;
        }

        return $table !== '' ? $table : null;
    }

    /**
     * @return array{class: ?string, table: string, alias: ?string}
     */
    public function root(): array {
        return $this->entities[0];
    }

    /**
     * @param array{class: ?string, table: string, alias: ?string} $entity
     */
    public function refName(array $entity): string {
        return $entity['alias'] ?? $entity['table'];
    }

    /**
     * @return array{class: ?string, table: string, alias: ?string}|null
     */
    public function entityFor(?string $prefix): ?array {
        if ($prefix === null || $prefix === '') {
            return $this->entities[0];
        }

        $found = $this->findRegistered($prefix);
        if ($found !== null) {
            return $found;
        }

        $class = ltrim($prefix, '\\');
        if (($table = self::tableOf($class)) !== null) {
            return ['class' => $class, 'table' => $table, 'alias' => null];
        }

        if ($this->strict && str_contains($prefix, '\\')) {
            throw new InvalidArgumentException("Class '{$prefix}' was not found or has no #[Table]");
        }

        return null;
    }

    /**
     * @return array{class: ?string, table: string, alias: ?string}|null
     */
    private function findRegistered(string $prefix): ?array {
        $normalized = ltrim($prefix, '\\');

        $tiers = [
            fn (array $e): bool => $e['alias'] === $prefix,
            fn (array $e): bool => $e['class'] !== null && $e['class'] === $normalized,
            fn (array $e): bool => $e['class'] !== null && self::shortName($e['class']) === $normalized,
            fn (array $e): bool => $e['table'] === $prefix,
            fn (array $e): bool => $e['class'] !== null && strcasecmp(self::shortName($e['class']), $normalized) === 0,
        ];

        foreach ($tiers as $matches) {
            $hits = array_values(array_filter($this->entities, $matches));

            if (count($hits) > 1 && $this->strict) {
                throw new InvalidArgumentException("Ambiguous reference '{$prefix}': more than one entity in query (use an alias)");
            }

            if ($hits !== []) {
                return $hits[0];
            }
        }

        return null;
    }

    private static function shortName(string $class): string {
        $pos = strrpos($class, '\\');

        return $pos === false ? $class : substr($class, $pos + 1);
    }

    /**
     * @param array{class: ?string, table: string, alias: ?string} $entity
     */
    public function column(array $entity, string $name): string {
        if ($name === '*' || $entity['class'] === null) {
            return $name;
        }

        $map = MetadataCache::getColumnMap($entity['class']);

        if (isset($map[$name])) {
            if ($this->strict) {
                $other = array_search($name, $map, true);
                if ($map[$name] !== $name && $other !== false && $other !== $name) {
                    throw new InvalidArgumentException(
                        "Ambiguous reference '{$name}' in " . self::shortName($entity['class']) . ": it is a property for column '{$map[$name]}' and a column for property '{$other}'",
                    );
                }
            }

            $resolved = $map[$name] ?? null;

            return is_string($resolved) && $resolved !== '' ? $resolved : $name;
        }

        if ($this->strict && !in_array($name, $map, true)) {
            throw new InvalidArgumentException("'{$name}' is not a mapped property or column of " . self::shortName($entity['class']));
        }

        return $name;
    }

    public function resolveFragment(string $sql): string {
        $parts = preg_split(
            '/(\'(?:[^\'\\\\]|\\\\.|\'\')*\'|"(?:[^"\\\\]|\\\\.|"")*"|`(?:[^`]|``)*`)/s',
            $sql,
            -1,
            PREG_SPLIT_DELIM_CAPTURE,
        );

        if (!is_array($parts)) {
            return $sql;
        }

        foreach ($parts as $i => $part) {
            if ($i % 2 === 1 || $part === '') {
                continue;
            }

            $parts[$i] = $this->resolveSegment($part);
        }

        return implode('', $parts);
    }

    private function resolveSegment(string $segment): string {
        $fqcn = '\\\\?[A-Za-z_]\w*(?:\\\\[A-Za-z_]\w*)*';

        $pattern = '/(?<![\w.:@$\\\\])(?:'
            . '(' . $fqcn . ')\.([A-Za-z_]\w*|\*)(?![\w(\\\\.])'
            . '|(\\\\?[A-Za-z_]\w*(?:\\\\[A-Za-z_]\w*)+)(?![\w(\\\\.])'
            . '|([A-Za-z_]\w*)(?![\w.(\\\\])'
            . ')/';

        $result = preg_replace_callback($pattern, function (array $matches): string {
            $full = $matches[0];
            $prefix = $matches[1];
            $name = $matches[2];
            $class = $matches[3] ?? '';
            $word = $matches[4] ?? '';

            if ($prefix !== '') {
                return $this->translateDotted($full, $prefix, $name);
            }

            if ($class !== '') {
                return $this->translateClassName($full, $class);
            }

            return $this->translateBareWord($full, $word);
        }, $segment);

        return is_string($result) ? $result : $segment;
    }

    private function translateDotted(string $original, string $prefix, string $name): string {
        $entity = $this->entityFor($prefix);
        if ($entity === null) {
            return $original;
        }

        return $this->refName($entity) . '.' . $this->column($entity, $name);
    }

    private function translateClassName(string $original, string $class): string {
        $entity = $this->entityFor($class);

        return $entity === null ? $original : $this->refName($entity);
    }

    private function translateBareWord(string $original, string $word): string {
        if (in_array(strtoupper($word), self::SQL_WORDS, true)) {
            return $original;
        }

        $root = $this->entities[0];
        if ($root['class'] === null) {
            return $original;
        }

        $map = MetadataCache::getColumnMap($root['class']);

        if (isset($map[$word]) && $map[$word] !== $word) {
            $resolved = $map[$word] ?? null;

            return $this->refName($root) . '.' . (is_string($resolved) && $resolved !== '' ? $resolved : $word);
        }

        return $original;
    }
}
