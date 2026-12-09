<?php

declare(strict_types=1);

namespace Mammu\Model;

use InvalidArgumentException;
use Mammu\Database\Dialect\DialectFactory;
use Mammu\Database\Dialect\DialectInterface;

final class QueryBuilder {
    /** @var list<string> */
    private array $allowedSqlFunctions = [
        'SUM', 'COUNT', 'AVG', 'MIN', 'MAX',
        'CONCAT', 'LEFT', 'RIGHT', 'UPPER', 'LOWER', 'TRIM', 'LENGTH',
        'DATE', 'YEAR', 'MONTH', 'DAY', 'NOW', 'CURDATE', 'CURTIME',
        'IF', 'CASE', 'COALESCE',
    ];

    private object $obj;

    /** @var array<string, mixed> */
    private array $query;

    /** @var array<string, mixed> */
    private array $configDb;

    private DialectInterface $dialect;
    private ?string $lockMode = null;
    private ReferenceResolver $resolver;

    /** @var list<array{0: string, 1?: mixed, 2?: mixed, 3?: mixed}> */
    private array $pending = [];

    private function paramName(): string {
        return 'p' . str_replace(['.', ' '], '_', uniqid('', true));
    }

    /**
     * @param array<string, mixed> $configDb
     */
    public function __construct(string $class, ?string $startWith, array $configDb, ?bool $strict = null) {
        $this->obj = new $class();
        $this->configDb = $configDb;
        $this->dialect = DialectFactory::fromConfig($configDb);
        $strictMode = $strict ?? (bool) ($configDb['strictQueries'] ?? false);
        $this->resolver = new ReferenceResolver($class, $strictMode);
        $this->query = [
            'fields' => null,
            'startWith' => $startWith,
            'wheres' => [],
            'orWheres' => [],
            'softWheres' => [],
            'innerJoins' => [],
            'leftJoins' => [],
            'order' => [],
            'groupBy' => [],
            'limit' => null,
            'offset' => null,
            'parses' => [],
            'isCount' => false,
            'asArray' => false,
            'database' => MetadataCache::getDatabase($class),
        ];
    }

    /** @return array<string, mixed> */
    public function getQuery(): array {
        return $this->query;
    }

    public function getObj(): object {
        return $this->obj;
    }

    public function getResolver(): ReferenceResolver {
        return $this->resolver;
    }

    /** @return array<string, mixed> */
    public function getConfigDb(): array {
        return $this->configDb;
    }

    public function getDatabaseName(): string {
        $database = $this->configDb['database'] ?? null;

        return is_string($database) ? $database : '';
    }

    public function dialect(): DialectInterface {
        return $this->dialect;
    }

    /**
     * Resolve the WHERE clauses and return them along with their parameters.
     *
     * @return array{0: string, 1: array<string, mixed>}
     */
    public function resolveWhereClauses(): array {
        $wheres = is_array($this->query['wheres'] ?? null) ? array_values($this->query['wheres']) : [];
        $orWheres = is_array($this->query['orWheres'] ?? null) ? array_values($this->query['orWheres']) : [];

        if ($wheres === [] && $orWheres === []) {
            return ['WHERE 1=0', []];
        }

        $userClause = implode(' AND ', $wheres);
        if ($orWheres !== []) {
            $or = implode(' OR ', $orWheres);
            $userClause = $userClause !== '' ? '(' . $userClause . ') OR ' . $or : $or;
            $userClause = '(' . $userClause . ')';
        }

        // Resolve deferred tokens.
        $resolved = $this->resolveReferences($userClause);

        // Extract the parameters that were collected during clause building.
        $parses = is_array($this->query['parses'] ?? null) ? $this->query['parses'] : [];

        return ['WHERE ' . $resolved, $parses];
    }

    public function setAlias(string $alias): void {
        $this->resolver->setRootAlias($alias);
    }

    public function setStrict(bool $strict): void {
        $this->resolver->setStrict($strict);
    }

    /**
     * @param array<mixed>|string $query
     * @param array<string, mixed>|null $parses
     */
    public function addAndWhere(string|array $query, ?array $parses = null): void {
        $condition = $this->buildConditionClause($query, $parses);
        if ($condition !== null) {
            $this->query['wheres'][] = $condition;
        }
    }

    /**
     * @param array<mixed>|string $query
     * @param array<string, mixed>|null $parses
     */
    public function addOrWhere(string|array $query, ?array $parses = null): void {
        $condition = $this->buildConditionClause($query, $parses);
        if ($condition !== null) {
            $this->query['orWheres'][] = $condition;
        }
    }

    /**
     * @param array<mixed>|string $query
     * @param array<string, mixed>|null $parses
     */
    public function addSoftWhere(string $key, string|array $query, ?array $parses = null): void {
        if (isset($this->query['softWheres'][$key])) {
            return;
        }
        $condition = $this->buildConditionClause($query, $parses);
        if ($condition !== null) {
            $this->query['softWheres'][$key] = $condition;
        }
    }

    /** @param list<mixed>|null $fields */
    public function setFields(?array $fields): void {
        if ($fields === null || $fields === []) {
            $this->query['fields'] = [];

            return;
        }
        $compiled = [];
        foreach ($fields as $item) {
            $compiled[] = $this->compileField($item);
        }
        $this->query['fields'] = $compiled;
    }

    public function setLimit(?int $limit): void {
        $this->query['limit'] = $limit;
    }

    public function setOffset(?int $offset): void {
        $this->query['offset'] = $offset;
    }

    public function addOrderBy(string $field, ?string $type = 'ASC'): void {
        $type = $type === null ? null : strtoupper(trim($type));
        if ($type === 'ASC' || $type === 'DESC') {
            $this->query['order'][] = $this->compileField($field) . ' ' . $type;

            return;
        }

        if ($type !== null && $type !== '') {
            throw new InvalidArgumentException("Invalid ORDER BY direction: use ASC or DESC (received: {$type})");
        }

        $this->assertSafeOrderExpression($field);
        $this->query['order'][] = $this->defer(['fragment', $field]);
    }

    public function addGroupBy(string $field): void {
        $this->query['groupBy'][] = $this->compileField($field);
    }

    public function setDatabase(string $database): void {
        $this->query['database'] = $database;
    }

    public function lockForUpdate(): void {
        $this->lockMode = 'for_update';
    }

    public function getLockMode(): ?string {
        return $this->lockMode;
    }

    /** @param array<int, string>|string $table */
    public function addInnerJoin(array|string $table, string $query): void {
        $this->registerJoin($table);
        $this->query['innerJoins'][] = ['table' => $table, 'query' => $query];
    }

    /** @param array<int, string>|string|null $table */
    public function addLeftJoin(array|string|null $table, string $query): void {
        $this->registerJoin($table);
        $this->query['leftJoins'][] = ['table' => $table, 'query' => $query];
    }

    /** @param array<int, string>|string|null $table */
    private function registerJoin(array|string|null $table): void {
        if ($table === null || $table === '') {
            return;
        }
        if (is_array($table)) {
            $class = $table[0] ?? null;
            $alias = $table[1] ?? null;
            if (is_string($class)) {
                $this->resolver->register($class, is_string($alias) ? $alias : null);
            }

            return;
        }

        $this->resolver->register($table);
    }

    public function setIsCount(bool $value): void {
        $this->query['isCount'] = $value;
    }

    public function setAsArray(bool $value): void {
        $this->query['asArray'] = $value;
    }

    public function setOrderNull(): void {
        $this->query['order'] = [];
    }

    public function setGroupByNull(): void {
        $this->query['groupBy'] = [];
    }

    public function prependField(string $field): void {
        $fields = is_array($this->query['fields']) ? $this->query['fields'] : [];
        array_unshift($fields, $field);
        $this->query['fields'] = $fields;
    }

    /**
     * @param array<int, string>|string $table
     * @param list<string> $fields
     */
    public function leftJoinAndSelect(array|string $table, string $attr, string $joinQuery, array $fields = []): void {
        $this->registerJoin($table);

        $relationClass = is_array($table) ? ($table[0] ?? '') : $table;
        $columnsMap = $relationClass !== '' && class_exists($relationClass) ? MetadataCache::getColumnMap($relationClass) : [];

        if (empty($this->query['fields'])) {
            $this->query['fields'] = [$this->compileField([$this->resolver->root()['table'], '*'])];
        }

        if ($columnsMap !== []) {
            if ($fields !== []) {
                $columnsToSelect = [];
                foreach ($fields as $field) {
                    $mapped = $columnsMap[$field] ?? $field;
                    if ($mapped !== '') {
                        $columnsToSelect[] = $mapped;
                    }
                }
            } else {
                $columnsToSelect = [];
                foreach ($columnsMap as $mapped) {
                    if (is_string($mapped) && $mapped !== '') {
                        $columnsToSelect[] = $mapped;
                    }
                }
            }

            $safeAttr = str_replace('.', '#', $attr);
            $prefix = is_array($table) && isset($table[1]) && $table[1] !== '' ? $table[1] : $relationClass;
            $entity = $this->resolver->entityFor($prefix);
            $ref = $entity !== null ? $this->resolver->refName($entity) : $prefix;
            $fieldsToAdd = array_map(function (string $column) use ($ref, $safeAttr): string {
                return $this->dialect->quoteIdentifier($ref) . '.' . $this->dialect->quoteIdentifier($column)
                    . ' AS ' . $this->dialect->quoteIdentifier($safeAttr . '_' . $column);
            }, $columnsToSelect);

            $this->query['fields'] = array_merge(is_array($this->query['fields']) ? $this->query['fields'] : [], $fieldsToAdd);
        }

        $this->query['leftJoins'][] = [
            'table' => $table,
            'query' => $joinQuery,
            'andSelect' => $attr,
        ];
    }

    public function compileField(mixed $field): string {
        if (is_string($field)) {
            if (ctype_digit($field)) {
                return $field;
            }

            if ($this->isSqlExpression($field)) {
                $this->assertSafeExpression($field);

                return $this->defer(['fragment', $field]);
            }

            if (str_starts_with(ltrim($field), '(')) {
                throw new InvalidArgumentException("Expression starting with '(' is not accepted as string; use ['subquery', 'SELECT ...']");
            }
        }

        if (is_array($field) && isset($field[0]) && $field[0] === 'subquery' && isset($field[1]) && is_string($field[1])) {
            return $field[1];
        }

        if (is_object($field) && isset($field->Field) && is_string($field->Field)) {
            return $field->Field;
        }

        $prefix = null;
        $name = null;
        $alias = null;

        if (is_string($field)) {
            $parts = preg_split('/\s+as\s+/i', $field);
            $fieldDefinition = is_array($parts) ? ($parts[0] ?? $field) : $field;
            $alias = is_array($parts) ? ($parts[1] ?? null) : null;
            $fieldParts = explode('.', $fieldDefinition);
            if (count($fieldParts) === 2) {
                [$prefix, $name] = $fieldParts;
            } else {
                $name = $fieldParts[0];
            }
        } elseif (is_array($field)) {
            $prefix = isset($field[0]) && is_string($field[0]) ? $field[0] : null;
            $name = isset($field[1]) && is_string($field[1]) ? $field[1] : (isset($field[0]) && is_string($field[0]) ? $field[0] : null);
            $alias = isset($field[2]) && is_string($field[2]) ? $field[2] : null;
            if (count($field) === 1 && is_string($field[0])) {
                $prefix = null;
                $name = $field[0];
            }
        }

        if (!is_string($name)) {
            return is_scalar($field) ? (string) $field : '';
        }

        return $this->defer(['field', $prefix, $name, $alias]);
    }

    private function resolveFieldSpec(?string $prefix, string $name, ?string $alias): string {
        $entity = $this->resolver->entityFor($prefix ?: null);
        if ($entity === null) {
            $ref = $prefix;
            $column = $name;
        } else {
            $ref = $this->resolver->refName($entity);
            $column = $this->resolver->column($entity, $name);
        }

        $compiledField = $this->dialect->quoteIdentifier((string) $ref) . '.' . $this->dialect->quoteIdentifier($column);
        if ($alias !== null && $alias !== '') {
            $compiledField .= ' AS ' . $this->dialect->quoteIdentifier($alias);
        }

        return $compiledField;
    }

    /**
     * @param array{0: string, 1?: mixed, 2?: mixed, 3?: mixed} $spec
     */
    private function defer(array $spec): string {
        $this->pending[] = $spec;

        return "\x01" . (count($this->pending) - 1) . "\x02";
    }

    public function finalize(string $sql): string {
        for ($i = 0; $i < 16 && str_contains($sql, "\x01"); $i++) {
            $resolved = preg_replace_callback('/\x01(\d+)\x02/', fn (array $m): string => $this->resolvePending((int) $m[1]), $sql);
            $sql = is_string($resolved) ? $resolved : $sql;
        }

        return $sql;
    }

    private function resolvePending(int $id): string {
        $spec = $this->pending[$id] ?? ['fragment', ''];

        return $spec[0] === 'field'
            ? $this->resolveFieldSpec(is_string($spec[1] ?? null) ? $spec[1] : null, is_string($spec[2] ?? null) ? $spec[2] : '*', is_string($spec[3] ?? null) ? $spec[3] : null)
            : $this->resolver->resolveFragment(is_string($spec[1] ?? null) ? $spec[1] : '');
    }

    public function resolveReferences(string $sql): string {
        return $this->resolver->resolveFragment($this->finalize($sql));
    }

    public function __clone() {
        $this->resolver = clone $this->resolver;
        $this->lockMode = null;
    }

    private function isSqlExpression(string $field): bool {
        $names = implode('|', array_map(static fn (string $function): string => preg_quote($function, '/'), $this->allowedSqlFunctions));

        return (bool) preg_match('/^\s*(?:' . $names . ')\s*\(/i', $field)
            || (bool) preg_match('/^\s*CASE\s/i', $field);
    }

    private function stripQuoted(string $sql): string {
        $result = preg_replace(
            '/\'(?:[^\'\\\\]|\\\\.|\'\')*\'|"(?:[^"\\\\]|\\\\.|"")*"|`(?:[^`]|``)*`/s',
            "''",
            $sql,
        );

        return is_string($result) ? $result : $sql;
    }

    private function assertSafeFragment(string $sql): void {
        $bare = $this->stripQuoted($sql);

        if (str_contains($bare, ';') || str_contains($bare, '--') || str_contains($bare, '/*') || str_contains($bare, '*/')) {
            throw new InvalidArgumentException("Invalid SQL fragment: ';' and comments are not allowed");
        }
    }

    private function assertSafeExpression(string $expr): void {
        $this->assertSafeFragment($expr);

        $bare = $this->stripQuoted($expr);
        $depth = 0;
        foreach (str_split($bare) as $char) {
            if ($char === '(') {
                $depth++;
            } elseif ($char === ')' && --$depth < 0) {
                break;
            }
        }
        if ($depth !== 0) {
            throw new InvalidArgumentException('Invalid SQL expression: unbalanced parentheses');
        }

        if (preg_match('/\b(SELECT|UNION|INSERT|UPDATE|DELETE|DROP|ALTER|TRUNCATE|CREATE|EXEC|EXECUTE|INTO|SLEEP|BENCHMARK|LOAD_FILE|WAITFOR)\b/i', $bare)) {
            throw new InvalidArgumentException('Invalid SQL expression: forbidden keyword');
        }
    }

    private function assertSafeOrderExpression(string $expr): void {
        if (preg_match('/^\s*[\w.\\\\`"\[\]]+(?:\s+(?:ASC|DESC))?(?:\s*,\s*[\w.\\\\`"\[\]]+(?:\s+(?:ASC|DESC))?)*\s*$/i', $expr)) {
            return;
        }

        if ($this->isSqlExpression($expr)) {
            $this->assertSafeExpression($expr);

            return;
        }

        throw new InvalidArgumentException("Invalid ORDER BY expression: {$expr}");
    }

    public function handleExtraQuery(string $query): string {
        return $this->finalize($this->deferFragment($query));
    }

    private function deferFragment(string $query): string {
        $this->assertSafeFragment($query);

        return $this->defer(['fragment', $query]);
    }

    public function handleTableName(): string {
        $databaseName = $this->configDb['database'] ?? null;

        return $this->dialect->quoteTable(MetadataCache::getTable($this->obj::class), is_string($databaseName) ? $databaseName : null);
    }

    public function handleFromClause(): string {
        $alias = $this->resolver->root()['alias'];
        if ($alias === null) {
            return $this->handleTableName();
        }

        return $this->handleTableName() . ' AS ' . $this->dialect->quoteIdentifier($alias);
    }

    public static function getHandleTableName(string $table, string $database = 'default', ?ModelContext $context = null): string {
        $ctx = $context ?? ModelContext::current();
        $configDb = $ctx->config->getSegments(['db', $database]);
        if (!is_array($configDb)) {
            throw new InvalidArgumentException(sprintf('Database config "%s" not found', $database));
        }
        $dialect = DialectFactory::fromConfig($configDb);
        $databaseName = $configDb['database'] ?? null;

        return $dialect->quoteTable($table, is_string($databaseName) ? $databaseName : null);
    }

    public function getAllFields(string $class): string {
        $columns = MetadataCache::getColumnMap($class);
        $table = $this->resolver->refName($this->resolver->root());

        if ($columns !== []) {
            $compiled = [];
            foreach ($columns as $column) {
                if (is_string($column) && $column !== '') {
                    $compiled[] = $this->dialect->quoteIdentifier($table) . '.' . $this->dialect->quoteIdentifier($column);
                }
            }
            if ($compiled !== []) {
                return implode(',', $compiled);
            }
        }

        return $this->dialect->quoteIdentifier($table) . '.*';
    }

    /** @return array<string, mixed>|false */
    public function getParses(): array|false {
        $parses = $this->query['parses'] ?? [];
        if (!is_array($parses) || $parses === []) {
            return false;
        }

        /** @var array<string, mixed> $parses */
        return $parses;
    }

    public function getRowQuery(): string {
        if (property_exists($this->obj, 'status')) {
            $this->addSoftWhere('status', ['status', '<>', -1]);
        }

        if (property_exists($this->obj, 'deletado')) {
            $this->addSoftWhere('deletado', ['deletado', 'IS NULL']);
        }

        $query = $this->writeQuery();
        $parses = $this->query['parses'] ?? [];
        if (is_array($parses)) {
            /** @var array<string, mixed> $parses */
            foreach ($parses as $key => $value) {
                $query = str_replace(':' . (string) $key, is_scalar($value) || $value === null ? (string) $value : '', $query);
            }
        }

        return $query;
    }

    public function writeQuery(): string {
        $primaryKeys = MetadataCache::getPrimaryKey($this->obj::class);
        $stringQuery = !empty($this->query['startWith']) ? (string) $this->query['startWith'] . ' ' : 'SELECT ';

        $limit = is_int($this->query['limit'] ?? null) ? $this->query['limit'] : null;
        $offset = is_int($this->query['offset'] ?? null) ? $this->query['offset'] : null;
        $topClause = $this->dialect->topClause($limit, $offset);
        if ($topClause !== '') {
            $stringQuery .= $topClause;
        }

        if ($topClause === '' && $offset !== null && $limit !== null) {
            $identity = method_exists($this->obj, 'getIdentityColumn') ? $this->obj->getIdentityColumn() : false;
            if (($this->query['order'] ?? []) === [] && is_string($identity) && $identity !== '') {
                $this->addOrderBy($this->obj::class . '.' . $identity, 'ASC');
            }
        }

        if (($this->query['isCount'] ?? false) === true) {
            $rootRef = $this->dialect->quoteIdentifier($this->resolver->refName($this->resolver->root()));
            $fieldsQuery = $primaryKeys !== []
                ? 'COUNT(' . $rootRef . '.' . $this->dialect->quoteIdentifier($primaryKeys[0]) . ') as qtd'
                : 'COUNT(*) as qtd';
            $this->query['order'] = [];
        } elseif (empty($this->query['fields'])) {
            if (!empty($this->query['innerJoins']) || !empty($this->query['leftJoins'])) {
                $fieldsQuery = $this->dialect->quoteIdentifier($this->resolver->refName($this->resolver->root())) . '.*';
            } else {
                $fieldsQuery = '*';
            }
        } else {
            $fields = is_array($this->query['fields']) ? $this->query['fields'] : [];
            $fieldsQuery = implode(', ', array_map(static fn (mixed $field): string => is_string($field) ? $field : '', $fields));
        }

        $stringQuery .= $fieldsQuery;
        $stringQuery .= ' FROM ' . $this->handleFromClause() . ' ';

        foreach (['innerJoins' => ' INNER JOIN ', 'leftJoins' => ' LEFT JOIN '] as $key => $joinSql) {
            $joins = is_array($this->query[$key] ?? null) ? $this->query[$key] : [];
            foreach ($joins as $itemJoin) {
                if (!is_array($itemJoin)) {
                    continue;
                }
                $table = $itemJoin['table'] ?? null;
                $query = is_string($itemJoin['query'] ?? null) ? $itemJoin['query'] : '';
                if (is_array($table)) {
                    $class = is_string($table[0] ?? null) ? $table[0] : null;
                    $alias = is_string($table[1] ?? null) ? $table[1] : null;
                    if ($class === null || $alias === null) {
                        continue;
                    }
                    $tableName = class_exists($class) ? Model::getTable($class) : $class;
                    $stringQuery .= $joinSql . $this->dialect->quoteIdentifier($tableName) . ' AS ' . $this->dialect->quoteIdentifier($alias) . ' ON ' . $this->handleExtraQuery($query) . ' ';
                } else {
                    if (is_string($table) && $table !== '') {
                        $tableName = class_exists($table) ? Model::getTable($table) : $table;
                        $stringQuery .= $joinSql . $this->dialect->quoteIdentifier($tableName) . ' ON ' . $this->handleExtraQuery($query) . ' ';
                    } elseif ($key === 'leftJoins') {
                        $stringQuery .= $joinSql . $this->handleExtraQuery($query) . ' ';
                    }
                }
            }
        }

        $userClause = '';
        $wheres = is_array($this->query['wheres'] ?? null) ? $this->query['wheres'] : [];
        $orWheres = is_array($this->query['orWheres'] ?? null) ? $this->query['orWheres'] : [];
        if ($wheres !== []) {
            $userClause = implode(' AND ', array_map(static fn (mixed $v): string => is_string($v) ? $v : '', $wheres));
        }
        if ($orWheres !== []) {
            $or = implode(' OR ', array_map(static fn (mixed $v): string => is_string($v) ? $v : '', $orWheres));
            $userClause = $userClause !== '' ? '(' . $userClause . ') OR ' . $or : $or;
            $userClause = '(' . $userClause . ')';
        }

        $soft = is_array($this->query['softWheres'] ?? null) ? array_values($this->query['softWheres']) : [];
        $whereParts = array_merge($userClause !== '' ? [$userClause] : [], array_map(static fn (mixed $v): string => is_string($v) ? $v : '', $soft));
        $whereParts = array_values(array_filter($whereParts, static fn (string $v): bool => $v !== ''));
        if ($whereParts !== []) {
            $stringQuery .= 'WHERE ' . implode(' AND ', $whereParts);
        }

        $groupBy = is_array($this->query['groupBy'] ?? null) ? $this->query['groupBy'] : [];
        if ($groupBy !== []) {
            $stringQuery .= ' GROUP BY ' . implode(', ', array_map(static fn (mixed $v): string => is_string($v) ? $v : '', $groupBy));
        }

        $order = is_array($this->query['order'] ?? null) ? $this->query['order'] : [];
        if ($order !== []) {
            $stringQuery .= ' ORDER BY ' . implode(', ', array_map(static fn (mixed $v): string => is_string($v) ? $v : '', $order));
        }

        if (($this->query['isCount'] ?? false) !== true) {
            $stringQuery .= $this->dialect->limitOffsetClause($limit, $offset);
        }

        // Append dialect-aware locking clause (e.g. FOR UPDATE).
        if ($this->lockMode !== null) {
            $stringQuery .= $this->dialect->lockClause();
        }

        return $this->finalize($this->collapseWhitespaceOutsideQuotes(trim($stringQuery)));
    }

    /**
     * Collapses formatting whitespace without touching quoted literals.
     */
    private function collapseWhitespaceOutsideQuotes(string $sql): string {
        $parts = preg_split(
            '/(\'(?:[^\'\\\\]|\\\\.|\'\')*\'|"(?:[^"\\\\]|\\\\.|"")*"|`(?:[^`]|``)*`)/s',
            $sql,
            -1,
            PREG_SPLIT_DELIM_CAPTURE,
        );

        if (!is_array($parts)) {
            return $sql;
        }

        foreach ($parts as $index => $part) {
            if ($index % 2 === 1) {
                continue;
            }

            $collapsed = preg_replace('/\s+/', ' ', $part);
            $parts[$index] = is_string($collapsed) ? $collapsed : $part;
        }

        return implode('', $parts);
    }

    /**
     * @param array<mixed>|string $query
     * @param array<string, mixed>|null $parses
     */
    private function buildConditionClause(string|array $query, ?array $parses = null): ?string {
        if (is_string($query)) {
            if (is_array($parses)) {
                foreach ($parses as $key => $item) {
                    $parse = $this->paramName();
                    $query = str_replace(':' . $key . ':', ':' . $parse, $query);
                    $this->query['parses'][$parse] = $item;
                }
            }

            return $this->deferFragment($query);
        }

        if ($this->isAssociativeCondition($query)) {
            return $this->buildAssocCondition($query);
        }

        return match (count($query)) {
            1 => $this->buildSingleCondition($query),
            2 => $this->buildTwoPartCondition($query),
            3 => $this->buildThreePartCondition($query),
            default => throw new InvalidArgumentException('Invalid WHERE condition format: ' . (string) json_encode($query)),
        };
    }

    /** @param array<mixed> $query */
    private function buildSingleCondition(array $query): string {
        $key = array_keys($query)[0];
        $parse = $this->paramName();
        $this->query['parses'][$parse] = $query[$key];

        return $this->compileField(is_string($key) ? $key : (string) $key) . ' = :' . $parse;
    }

    /** @param array<mixed> $query */
    private function buildTwoPartCondition(array $query): ?string {
        $first = $query[0] ?? null;
        $second = $query[1] ?? null;
        if (is_string($first) && in_array(strtoupper($first), ['OR', 'AND'], true) && is_array($second)) {
            $conditions = array_values(array_filter(array_map(fn (mixed $condition): ?string => is_array($condition) || is_string($condition) ? $this->buildConditionClause($condition) : null, $second)));
            if ($conditions === []) {
                return null;
            }

            return '(' . implode(' ' . strtoupper($first) . ' ', $conditions) . ')';
        }

        if (is_string($second) && in_array(strtoupper($second), ['IS NULL', 'IS NOT NULL'], true)) {
            return $this->compileField($first) . ' ' . strtoupper($second);
        }

        throw new InvalidArgumentException('Invalid WHERE condition format: ' . (string) json_encode($query));
    }

    /** @param array<mixed> $query */
    private function buildThreePartCondition(array $query): string {
        $field = $query[0] ?? null;
        $operatorRaw = $query[1] ?? null;
        $value = $query[2] ?? null;
        if (!is_string($operatorRaw)) {
            throw new InvalidArgumentException('Invalid WHERE condition format: ' . (string) json_encode($query));
        }
        $operator = strtoupper(trim($operatorRaw));

        if (in_array($operator, ['IS NULL', 'IS NOT NULL'], true)) {
            return $this->compileField($field) . ' ' . $operator;
        }

        if (in_array($operator, $this->getAcceptComparativeOperators(), true)) {
            $parse = $this->paramName();
            $this->query['parses'][$parse] = $value;

            return $this->compileField($field) . ' ' . $operator . ' :' . $parse;
        }

        if (in_array($operator, ['BETWEEN', 'NOT BETWEEN'], true) && is_array($value) && count($value) === 2) {
            [$from, $to] = array_values($value);
            $parseFrom = $this->paramName();
            $parseTo = $this->paramName();
            $this->query['parses'][$parseFrom] = $from;
            $this->query['parses'][$parseTo] = $to;

            return $this->compileField($field) . ' ' . $operator . ' :' . $parseFrom . ' AND :' . $parseTo;
        }

        if (in_array($operator, ['IN', 'NOT IN'], true) && is_array($value)) {
            if ($value === []) {
                return $operator === 'IN' ? '0=1' : '1=1';
            }
            $placeholders = [];
            foreach ($value as $itemIn) {
                $parse = $this->paramName();
                $placeholders[] = ':' . $parse;
                $this->query['parses'][$parse] = $itemIn;
            }

            return $this->compileField($field) . ' ' . $operator . ' (' . implode(',', $placeholders) . ')';
        }

        throw new InvalidArgumentException('Invalid WHERE condition format: ' . (string) json_encode($query));
    }

    /** @param array<mixed> $query */
    private function isAssociativeCondition(array $query): bool {
        if ($query === [] || array_is_list($query)) {
            return false;
        }

        foreach (array_keys($query) as $key) {
            if (!is_string($key)) {
                return false;
            }
        }

        return true;
    }

    /** @param array<string, mixed> $query */
    private function buildAssocCondition(array $query): string {
        $parts = [];

        foreach ($query as $key => $value) {
            $field = $this->compileField($key);

            if ($value === null) {
                $parts[] = $field . ' IS NULL';
            } elseif (is_array($value)) {
                if ($value === []) {
                    $parts[] = '0=1';
                    continue;
                }
                $placeholders = [];
                foreach ($value as $item) {
                    $parse = $this->paramName();
                    $placeholders[] = ':' . $parse;
                    $this->query['parses'][$parse] = $item;
                }
                $parts[] = $field . ' IN (' . implode(',', $placeholders) . ')';
            } else {
                $parse = $this->paramName();
                $this->query['parses'][$parse] = $value;
                $parts[] = $field . ' = :' . $parse;
            }
        }

        return count($parts) === 1 ? $parts[0] : '(' . implode(' AND ', $parts) . ')';
    }

    /** @return list<string> */
    private function getAcceptComparativeOperators(): array {
        return ['=', '<>', '!=', '>', '<', '>=', '<=', 'LIKE', 'NOT LIKE'];
    }
}
