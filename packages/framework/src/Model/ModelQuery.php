<?php

declare(strict_types=1);

namespace Mammu\Model;

use InvalidArgumentException;
use LogicException;
use Mammu\Database\Read;
use RuntimeException;

class ModelQuery {
    private QueryBuilder $builder;
    private QueryHydrator $hydrator;
    private Read $read;
    private ModelContext $context;

    public function __construct(string $class, ?string $startWith = null, ?ModelContext $context = null) {
        $this->context = $context ?? ModelContext::current();
        $configDb = $this->context->config->getSegments(['db', MetadataCache::getDatabase($class)]);
        $this->builder = new QueryBuilder($class, $startWith, is_array($configDb) ? $configDb : [], (bool) $this->context->config->get('settings.strictQueries', false));
        $this->hydrator = new QueryHydrator($class);
        $this->read = $this->context->read;
    }

    public function __clone() {
        $this->builder = clone $this->builder;
        $this->hydrator = clone $this->hydrator;
    }

    public function lockForUpdate(): self {
        $this->builder->lockForUpdate();

        return $this;
    }

    public static function getHandleTableName(string $table, string $database = 'default', ?ModelContext $context = null): string {
        return QueryBuilder::getHandleTableName($table, $database, $context);
    }

    /**
     * @param array<mixed>|string $query
     * @param array<string, mixed>|null $parses
     */
    public function andWhere(string|array $query, ?array $parses = null): self {
        $this->builder->addAndWhere($query, $parses);

        return $this;
    }

    /**
     * @param array<mixed>|string $query
     * @param array<string, mixed>|null $parses
     */
    public function orWhere(string|array $query, ?array $parses = null): self {
        $this->builder->addOrWhere($query, $parses);

        return $this;
    }

    /** @param list<mixed>|null $fields */
    public function fields(?array $fields = null): self {
        $this->builder->setFields($fields);

        return $this;
    }

    /** @param array<int, string>|string $table */
    public function innerJoin(array|string $table, string $query, ?string $on = null): self {
        if ($on !== null) {
            [$table, $query] = [[$table, $query], $on];
        }
        $this->builder->addInnerJoin($table, $query);

        return $this;
    }

    /** @param array<int, string>|string|null $table */
    public function leftJoin(array|string|null $table, string $query, ?string $on = null): self {
        if ($on !== null && $table !== null) {
            [$table, $query] = [[$table, $query], $on];
        }
        $this->builder->addLeftJoin($table, $query);

        return $this;
    }

    public function alias(string $alias): self {
        $this->builder->setAlias($alias);

        return $this;
    }

    public function strict(bool $strict = true): self {
        $this->builder->setStrict($strict);

        return $this;
    }

    public function orderBy(string $field, ?string $type = 'ASC'): self {
        $this->builder->addOrderBy($field, $type);

        return $this;
    }

    public function limit(int $limit): self {
        $this->builder->setLimit($limit);

        return $this;
    }

    public function offset(int $offset): self {
        $this->builder->setOffset($offset);

        return $this;
    }

    public function groupBy(string $field): self {
        $this->builder->addGroupBy($field);

        return $this;
    }

    public function database(string $database): self {
        $this->builder->setDatabase($database);

        return $this;
    }

    public function asArray(): self {
        $this->builder->setAsArray(true);

        return $this;
    }

    /**
     * @param array<int, string>|string $table
     * @param list<string> $fields
     */
    public function leftJoinAndSelect(array|string $table, string $attr, string $query, array $fields = []): self {
        $this->builder->leftJoinAndSelect($table, $attr, $query, $fields);

        return $this;
    }

    /** @return object|array<string, mixed>|false */
    public function one(): object|array|bool {
        $this->builder->setLimit(1);

        return $this->execute();
    }

    /** @return list<mixed>|array<string, mixed>|object|bool|int */
    public function all(): mixed {
        return $this->execute();
    }

    public function count(): int {
        $this->builder->setIsCount(true);

        $result = $this->execute();

        return is_int($result) ? $result : 0;
    }

    public function countAll(): int {
        $countTotal = clone $this;
        $countTotal->builder->setIsCount(true);
        $countTotal->builder->setLimit(null);
        $countTotal->builder->setOffset(null);
        $countTotal->builder->setOrderNull();
        $countTotal->builder->setGroupByNull();

        $result = $countTotal->execute();

        return is_int($result) ? $result : 0;
    }

    /** @return object|array<mixed>|int|bool */
    public function execute(): object|array|int|bool {
        $obj = $this->builder->getObj();
        $softDeleteProp = MetadataCache::getSoftDeleteProp($obj::class);
        if ($softDeleteProp !== null) {
            $this->builder->addSoftWhere('deleted_date', [$softDeleteProp, 'IS NULL']);
        }

        $query = $this->builder->getQuery();
        $sql = $this->builder->writeQuery();
        $parses = $this->builder->getParses();
        $database = is_string($query['database'] ?? null) ? $query['database'] : MetadataCache::getDatabase($obj::class);

        $rows = $this->read->raw($sql, is_array($parses) ? $parses : [], $database);

        return $this->hydrator->hydrateResult($rows, $query, count($rows));
    }

    public function exist(): bool {
        $this->builder->setLimit(1);
        $this->builder->setFields(['1']);
        $this->builder->setAsArray(true);
        $result = $this->execute();

        return is_array($result) ? $result !== [] : $result !== false;
    }

    public function sum(string $field): float {
        $this->builder->setLimit(1);
        $this->builder->setFields(['SUM(' . $this->builder->compileField($field) . ') AS result']);
        $this->builder->setAsArray(true);
        $result = $this->execute();

        if (is_array($result) && array_key_exists('result', $result) && $result['result'] !== null && $result['result'] !== '') {
            return (float) $result['result'];
        }

        return 0.0;
    }

    /**
     * @return array{itens: list<mixed>, paginator: array{itens: array{total: int, perPage: int, inThisPage: int}, pages: array{atual: int, estimated: int, hasBefore: bool, hasAfter: bool}}}
     */
    public function paginator(int|string $page = 1, int|string $itemsPerPage = 25, ?callable $callbackFunction = null): array {
        $page = (int) $page;
        $itemsPerPage = (int) $itemsPerPage;

        if ($page < 1) {
            $page = 1;
        }

        $initIn = $page === 1 ? 0 : (($page - 1) * $itemsPerPage);

        $this->builder->setAsArray(true);
        $this->builder->setLimit($itemsPerPage);
        $this->builder->setOffset($initIn);

        $query = $this->builder->getQuery();
        if (empty($query['fields'])) {
            $obj = $this->builder->getObj();
            $this->builder->setFields([MetadataCache::getTable($obj::class) . '.*']);
        }

        $obj = $this->builder->getObj();
        $primaryKeys = MetadataCache::getPrimaryKey($obj::class);
        $primary = $primaryKeys[0] ?? 'id';
        $countField = 'COUNT(' . $this->builder->compileField([$obj::class, $primary]) . ') OVER () AS totalItensFromPagination';
        $this->builder->prependField($countField);

        $items = $this->execute();
        $items = is_array($items) ? array_values($items) : [];

        $total = isset($items[0]['totalItensFromPagination']) ? (int) $items[0]['totalItensFromPagination'] : 0;
        $estimatedPages = $itemsPerPage > 0 ? (int) ceil($total / $itemsPerPage) : 0;

        $paginatorData = [
            'itens' => [
                'total' => $total,
                'perPage' => $itemsPerPage,
                'inThisPage' => count($items),
            ],
            'pages' => [
                'atual' => $page,
                'estimated' => $estimatedPages,
                'hasBefore' => $page > 1,
                'hasAfter' => $page < $estimatedPages,
            ],
        ];

        foreach ($items as &$item) {
            if (is_array($item)) {
                unset($item['totalItensFromPagination']);
            }
        }
        unset($item);

        $result = ['itens' => $items, 'paginator' => $paginatorData];

        return $callbackFunction === null ? $result : $callbackFunction($result);
    }

    /**
     * @param array<string, mixed>|null $parseString
     */
    public function query(string $query, ?array $parseString = null, ?string $database = null): mixed {
        $builderQuery = $this->builder->getQuery();
        $fields = is_array($builderQuery['fields'] ?? null) ? $builderQuery['fields'] : [];
        $verb = !empty($builderQuery['startWith']) ? (string) $builderQuery['startWith'] . ' ' : 'SELECT ';

        if ($fields === []) {
            $query = $verb . '* FROM ' . $this->builder->handleFromClause() . ' ' . $query;
        } else {
            $query = $verb . implode(', ', $fields) . ' FROM ' . $this->builder->handleFromClause() . ' ' . $query;
        }

        $query = $this->builder->resolveReferences($query);
        $obj = $this->builder->getObj();
        $database ??= MetadataCache::getDatabase($obj::class);

        $rows = $this->read->raw($query, $parseString ?? [], $database);

        return $this->hydrator->hydrateResult($rows, $builderQuery, count($rows));
    }

    /**
     * Atomically increment a numeric column by a given amount.
     *
     * Uses a single-parameterized UPDATE statement (col = col + :amount),
     * avoiding a preliminary read. Returns the number of affected rows,
     * *not* the new column value.
     *
     * Constraints:
     * - The column is validated against the model's column map; arbitrary
     *   SQL identifiers are rejected.
     * - The amount must be a positive integer or float.
     * - Soft-delete filters are preserved automatically.
     * - Predicates (andWhere/orWhere) must be set to scope the update,
     *   or primary key values must be available on the model class.
     *   An update without any WHERE predicate throws an exception.
     * - Joins, LIMIT, and OFFSET are rejected for safety.
     *
     * @param string $column  Property name (mapped to the real column).
     * @param int|float $amount Positive increment value.
     * @return int Number of affected rows (0 when the predicate matched nothing).
     */
    public function increment(string $column, int|float $amount = 1): int {
        $this->assertSafeForAtomicUpdate('increment');

        $property = $column;
        $class = $this->builder->getObj()::class;
        $mappedColumn = MetadataCache::getColumnByProp($class, $property);
        $columnName = is_string($mappedColumn) && $mappedColumn !== '' ? $mappedColumn : $property;

        if ($amount <= 0) {
            throw new InvalidArgumentException(sprintf('increment() requires a positive amount; received %s.', $amount));
        }

        [$terms, $params] = $this->buildAtomicWhere($class);

        return $this->context->update->atomicUpdate(
            table: MetadataCache::getTable($class),
            column: $columnName,
            amount: $amount,
            terms: $terms,
            params: $params,
            database: MetadataCache::getDatabase($class),
        );
    }

    /**
     * Atomically decrement a numeric column by a given amount.
     *
     * @param string $column  Property name (mapped to the real column).
     * @param int|float $amount Positive decrement value.
     * @return int Number of affected rows.
     */
    public function decrement(string $column, int|float $amount = 1): int {
        $this->assertSafeForAtomicUpdate('decrement');

        $property = $column;
        $class = $this->builder->getObj()::class;
        $mappedColumn = MetadataCache::getColumnByProp($class, $property);
        $columnName = is_string($mappedColumn) && $mappedColumn !== '' ? $mappedColumn : $property;

        if ($amount <= 0) {
            throw new InvalidArgumentException(sprintf('decrement() requires a positive amount; received %s.', $amount));
        }

        [$terms, $params] = $this->buildAtomicWhere($class);

        return $this->context->update->atomicUpdate(
            table: MetadataCache::getTable($class),
            column: $columnName,
            amount: -$amount,
            terms: $terms,
            params: $params,
            database: MetadataCache::getDatabase($class),
        );
    }

    /**
     * Build the WHERE clause for atomic update operations.
     *
     * Uses explicit predicates (andWhere/orWhere) set on the query builder.
     * Soft-delete filters are always appended.
     *
     * @return array{0: string, 1: array<string, mixed>}
     */
    private function buildAtomicWhere(string $class): array {
        [$whereClause, $params] = $this->builder->resolveWhereClauses();

        if (str_starts_with($whereClause, 'WHERE 1=0')) {
            throw new LogicException(
                'increment() / decrement() requires explicit predicates via andWhere() or orWhere() to scope the update.',
            );
        }

        $table = MetadataCache::getTable($class);
        $dialect = $this->builder->dialect();
        $quotedTable = $dialect->quoteIdentifier($table);

        // Ensure column map is populated before looking up soft-delete column.
        MetadataCache::getColumnMap($class);

        // Append soft-delete predicates.
        $softDeleteProp = MetadataCache::getSoftDeleteProp($class);
        if ($softDeleteProp !== null) {
            $softColumn = MetadataCache::getColumnByProp($class, $softDeleteProp);
            $softColumnName = is_string($softColumn) && $softColumn !== '' ? $softColumn : $softDeleteProp;
            $whereClause .= ' AND ' . $quotedTable . '.' . $dialect->quoteIdentifier($softColumnName) . ' IS NULL';
        }

        return [$whereClause, $params];
    }

    /**
     * Assert that the current query state is safe for atomic update operations.
     */
    private function assertSafeForAtomicUpdate(string $operation): void {
        $query = $this->builder->getQuery();

        if (!empty($query['innerJoins'])) {
            throw new InvalidArgumentException(sprintf('%s() does not support JOINs.', $operation));
        }

        if (!empty($query['leftJoins'])) {
            throw new InvalidArgumentException(sprintf('%s() does not support JOINs.', $operation));
        }

        if ($query['limit'] !== null) {
            throw new InvalidArgumentException(sprintf('%s() does not support LIMIT.', $operation));
        }

        if ($query['offset'] !== null) {
            throw new InvalidArgumentException(sprintf('%s() does not support OFFSET.', $operation));
        }
    }

    public function getRowQuery(): string {
        return $this->builder->getRowQuery();
    }

    /** @return array<string, mixed>|false */
    public function getParses(): array|false {
        return $this->builder->getParses();
    }

    public function getAllFields(string $class): string {
        return $this->builder->getAllFields($class);
    }

    /** @return array<string, mixed> */
    public function debug(): array {
        return [
            'sql' => $this->builder->writeQuery(),
            'params' => $this->builder->getParses(),
            'database' => $this->builder->getQuery()['database'] ?? null,
        ];
    }

    public function dump(): never {
        throw new RuntimeException('ModelQuery::dump() is disabled. Use debug() instead.');
    }
}
