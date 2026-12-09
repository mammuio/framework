<?php

declare(strict_types=1);

namespace Mammu\Model;

use BackedEnum;
use Mammu\Database\Dialect\DialectFactory;
use Mammu\Enum\DbDriver;
use PDO;
use ReflectionAttribute;
use ReflectionClass;
use RuntimeException;

class Model {
    public function __construct() {
        if (method_exists($this, 'onConstruct')) {
            $this->onConstruct();
        }
    }

    /**
     * @param list<ReflectionAttribute<object>> $attributes
     * @return list<ReflectionAttribute<object>>
     */
    private static function findAttributeByType(array $attributes, string $type): array {
        return MetadataCache::findAttributeByType($attributes, $type);
    }

    public static function getTable(string|object $class): string {
        $className = is_object($class) ? $class::class : $class;
        $table = self::findAttributeByType((new ReflectionClass($className))->getAttributes(), 'Table');
        if ($table !== []) {
            $args = $table[0]->getArguments();
            $name = $args[0] ?? $args['name'] ?? null;
            if (is_string($name) && $name !== '') {
                return $name;
            }
        }

        throw new RuntimeException(sprintf('Model "%s" must declare a #[Table] attribute.', $className));
    }

    public static function getDatabase(string|object $class): string {
        $className = is_object($class) ? $class::class : $class;
        $database = self::findAttributeByType((new ReflectionClass($className))->getAttributes(), 'Database');
        if ($database !== []) {
            $args = $database[0]->getArguments();
            $name = $args[0] ?? $args['name'] ?? null;
            if (is_string($name) && $name !== '') {
                return $name;
            }
        }

        return 'default';
    }

    /**
     * @return list<string>
     */
    public static function getPrimaryKey(string $class, string $type = 'column'): array {
        $refClass = new ReflectionClass($class);
        $primary = [];

        foreach ($refClass->getProperties() as $property) {
            $attributes = $property->getAttributes();
            $primaryKey = self::findAttributeByType($attributes, 'PrimaryKey');
            if ($primaryKey === []) {
                continue;
            }

            if ($type === 'prop') {
                $primary[] = $property->getName();
            } else {
                $column = MetadataCache::getColumnByProp($class, $property->getName());
                $primary[] = is_string($column) && $column !== '' ? $column : $property->getName();
            }
        }

        return $primary;
    }

    /**
     * @return list<object>
     */
    public function getColumnsForTable(?ModelContext $context = null): array {
        $ctx = $context ?? ModelContext::current();
        $columns = $ctx->connections->getColumnsForTable(self::getTable($this::class), self::getDatabase($this::class));

        return array_map(static fn (array $column): object => (object) $column, $columns);
    }

    /**
     * Legacy spelling kept for compatibility with existing PSF models.
     *
     * @return list<object>
     */
    public function getColunsForTable(?ModelContext $context = null): array {
        return $this->getColumnsForTable($context);
    }

    /**
     * @return list<string>
     */
    public function getPrimarysKeys(?ModelContext $context = null): array {
        $primary = [];

        foreach ($this->getColumnsForTable($context) as $column) {
            $field = $column->Field ?? null;
            if (($column->Key ?? null) === 'PRI' && is_string($field)) {
                $primary[] = $field;
            }
        }

        return $primary;
    }

    /**
     * @return array{terms: string, params: array<string, mixed>}
     */
    private function getPrimaryBindings(?ModelContext $context = null): array {
        $ctx = $context ?? ModelContext::current();
        $class = $this::class;
        $dbName = self::getDatabase($class);
        $configDb = $ctx->config->getSegments(['db', $dbName]);
        if (!is_array($configDb)) {
            throw new RuntimeException(sprintf('Database config "%s" not found.', $dbName));
        }

        $primaryProps = MetadataCache::getPrimaryKeyProperties($class);
        if ($primaryProps === []) {
            throw new RuntimeException('DB Error - Primary Key Not Found');
        }

        $dialect = DialectFactory::fromConfig($configDb);
        $table = self::getTable($class);
        $parts = [];
        $params = [];

        foreach ($primaryProps as $prop) {
            $placeholder = 'pk_bind_' . $prop;
            $column = MetadataCache::getColumnByProp($class, $prop);
            $columnName = is_string($column) && $column !== '' ? $column : $prop;
            $parts[] = $dialect->quoteIdentifier($table) . '.' . $dialect->quoteIdentifier($columnName) . ' = :' . $placeholder;
            $params[$placeholder] = $this->{$prop} ?? null;
        }

        return ['terms' => 'WHERE ' . implode(' AND ', $parts), 'params' => $params];
    }

    /**
     * @return string|list<string>
     */
    public function getPrimarysQuery(bool $query = false, ?ModelContext $context = null): string|array {
        $class = $this::class;
        $primaryProps = MetadataCache::getPrimaryKeyProperties($class);
        if ($primaryProps === []) {
            throw new RuntimeException('DB Error - Primary Key Not Found');
        }

        if (!$query) {
            return $primaryProps;
        }

        $ctx = $context ?? ModelContext::current();
        $dbName = self::getDatabase($class);
        $configDb = $ctx->config->getSegments(['db', $dbName]);
        if (!is_array($configDb)) {
            throw new RuntimeException(sprintf('Database config "%s" not found.', $dbName));
        }

        $dialect = DialectFactory::fromConfig($configDb);
        $pdo = $ctx->connections->getConnection($dbName);
        $table = self::getTable($class);

        $parts = array_map(function (string $prop) use ($class, $dialect, $pdo, $table): string {
            $column = MetadataCache::getColumnByProp($class, $prop);
            $columnName = is_string($column) && $column !== '' ? $column : $prop;
            $value = $this->{$prop} ?? null;
            $quoted = $value === null ? 'NULL' : $pdo->quote((string) $value);

            return $dialect->quoteIdentifier($table) . '.' . $dialect->quoteIdentifier($columnName) . ' = ' . $quoted;
        }, $primaryProps);

        return implode(' AND ', $parts);
    }

    /** @param array<string, mixed>|object $values */
    public function assign(object|array $values, bool $force = false): static {
        $items = is_object($values) ? get_object_vars($values) : $values;
        foreach ($items as $key => $value) {
            if ($force || property_exists($this, (string) $key)) {
                $this->{(string) $key} = $value;
            }
        }

        return $this;
    }

    /**
     * Creates a new row and returns structured result with identity info.
     *
     * Primary-key handling:
     * - Properties marked with #[Generated] are excluded from INSERT;
     *   their value is filled from the database's lastInsertId() when
     *   a single auto-generated PK exists.
     * - Properties without #[Generated] are treated as user-supplied
     *   and are always included in the INSERT payload.
     * - For composite keys the method never uses lastInsertId().
     *
     * @return CreateResult
     */
    public function create(?ModelContext $context = null): CreateResult {
        $ctx = $context ?? ModelContext::current();
        $class = $this::class;
        $table = self::getTable($class);
        $database = self::getDatabase($class);

        $primaryProps = MetadataCache::getPrimaryKeyProperties($class);
        $generatedProps = MetadataCache::getGeneratedPrimaryKeyProperties($class);
        $isSingleAutoGenerated = count($primaryProps) === 1
            && count($generatedProps) === 1
            && $primaryProps[0] === $generatedProps[0];

        // serializeFields with removePrimarys=true removes ALL PK columns.
        // For non-generated (user-supplied) PKs we need to re-add them.
        $fields = self::serializeFields($this, true, $ctx);

        if ($fields === []) {
            return new CreateResult(success: false);
        }

        // Re-add non-generated PK columns to the payload.
        foreach ($primaryProps as $prop) {
            if (in_array($prop, $generatedProps, true)) {
                continue;
            }

            $column = MetadataCache::getColumnByProp($class, $prop);
            $columnName = is_string($column) && $column !== '' ? $column : $prop;

            if (property_exists($this, $prop)) {
                $value = $this->{$prop};
                if ($value !== null && $value !== '') {
                    $fields[$columnName] = $value;
                }
            }
        }

        $id = $ctx->create->insert($table, $fields, $database);

        // Handle identity assignment.
        if ($id !== false && $id !== '') {
            if ($isSingleAutoGenerated) {
                $prop = $generatedProps[0];
                $this->{$prop} = is_numeric($id) ? (int) $id : $id;
            }

            return new CreateResult(success: true, identity: $id);
        }

        return new CreateResult(success: false);
    }

    /** @return array<string, mixed> */
    public function toArray(?ModelContext $context = null): array {
        $ctx = $context ?? ModelContext::current();
        $result = [];

        foreach ($ctx->connections->getColumnsForTable(self::getTable($this::class), self::getDatabase($this::class)) as $item) {
            $field = $item['Field'] ?? null;
            $fieldName = is_string($field) ? $field : null;
            if ($fieldName !== null && property_exists($this, $fieldName)) {
                $result[$fieldName] = $this->{$fieldName};
            }
        }

        return $result;
    }

    public function getTableName(): string {
        return self::getTable($this::class);
    }

    public function getIdentityColumn(?ModelContext $context = null): string|false {
        $ctx = $context ?? ModelContext::current();
        $database = self::getDatabase($this::class);
        $configDb = $ctx->config->getSegments(['db', $database]);
        $driver = $configDb['driver'] ?? null;
        $driverValue = $driver instanceof BackedEnum ? $driver->value : $driver;

        if ($driver === DbDriver::SQLServer || (int) $driverValue === DbDriver::SQLServer->value) {
            $statement = $ctx->connections->getConnection($database)->prepare(
                "SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_NAME = :table AND COLUMNPROPERTY(OBJECT_ID(TABLE_SCHEMA + '.' + TABLE_NAME), COLUMN_NAME, 'IsIdentity') = 1",
            );
            $statement->execute(['table' => self::getTable($this::class)]);
            $columns = $statement->fetchAll(PDO::FETCH_ASSOC);
            $statement->closeCursor();
            $first = $columns[0]['COLUMN_NAME'] ?? false;

            return is_string($first) ? $first : false;
        }

        return false;
    }

    /** @return array<string, mixed> */
    public static function serializeFields(object $object, bool $removePrimarys = false, ?ModelContext $context = null): array {
        return ModelSerializer::serializeFields($object, $removePrimarys, $context);
    }

    /**
     * @param array<string, mixed> $data
     * @param list<array<string, mixed>>|null $joins
     * @return object|array<string, mixed>|null
     */
    public static function serializeData(string $class, array $data, bool $asArray = false, ?array $joins = []): object|array|null {
        return ModelSerializer::serializeData($class, $data, $asArray, $joins ?? []);
    }

    public static function getPropByColumn(string $class, string $column): string|false {
        return ModelHydrator::getPropByColumn($class, $column);
    }

    /**
     * @param string|list<string>|null $prop
     * @return string|list<string|null>|array<string, string|null>|false
     */
    public static function getColumnByProp(string $class, string|array|null $prop = null): string|array|false {
        if (is_array($prop)) {
            $result = [];
            foreach ($prop as $item) {
                $column = MetadataCache::getColumnByProp($class, $item);
                $result[] = is_string($column) ? $column : null;
            }

            return $result;
        }

        return ModelHydrator::getColumnByProp($class, $prop);
    }

    public static function propIsEnum(string $class, string $property): mixed {
        return ModelHydrator::propIsEnum($class, $property);
    }

    public function save(?ModelContext $context = null): int {
        $ctx = $context ?? ModelContext::current();
        $primaryProps = MetadataCache::getPrimaryKeyProperties($this::class);
        $fields = self::serializeFields($this, false, $ctx);

        foreach ($primaryProps as $prop) {
            $column = MetadataCache::getColumnByProp($this::class, $prop);
            $columnName = is_string($column) && $column !== '' ? $column : $prop;
            unset($fields[$columnName]);
        }

        $bindings = $this->getPrimaryBindings($ctx);

        return $ctx->update->update(
            table: self::getTable($this::class),
            data: $fields,
            terms: $bindings['terms'],
            params: $bindings['params'],
            database: self::getDatabase($this::class),
        );
    }

    public function delete(?ModelContext $context = null): bool|int {
        $ctx = $context ?? ModelContext::current();
        $refClass = new ReflectionClass($this::class);

        foreach ($refClass->getProperties() as $property) {
            $attributes = $property->getAttributes();
            $columnDeleted = self::findAttributeByType($attributes, 'ColumnDeletedDate');
            if ($columnDeleted === []) {
                continue;
            }

            $typeValue = null;
            $typeAttr = self::findAttributeByType($attributes, 'Type');
            if ($typeAttr !== []) {
                $typeArgs = $typeAttr[0]->getArguments();
                $typeValue = $typeArgs[0] ?? $typeArgs['type'] ?? null;
            }

            $this->{$property->getName()} = in_array($typeValue, ['timestamp', 'bigint'], true) ? time() : date('Y-m-d H:i:s');

            return $this->save($ctx);
        }

        $bindings = $this->getPrimaryBindings($ctx);
        $ctx->delete->delete(
            table: self::getTable($this::class),
            terms: $bindings['terms'],
            params: $bindings['params'],
            database: self::getDatabase($this::class),
        );

        return true;
    }
}
