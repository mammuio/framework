<?php

declare(strict_types=1);

namespace Mammu\Database\Command;

use Mammu\Database\Dialect\DialectFactory;
use Mammu\Database\Dialect\DialectInterface;
use Mammu\Enum\DbDriver;
use Mammu\Model\MetadataCache;
use Phinx\Console\Command\AbstractCommand;
use Phinx\Db\Adapter\AdapterInterface;
use Phinx\Db\Table\Column;
use RuntimeException;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

class ModelAwareMigration extends AbstractCommand {
    protected function configure(): void {
        parent::configure();

        $this->setName('make:migration-from-model')
            ->setDescription('Creates a new migration file by comparing a Model class with the current database state.')
            ->addArgument('model', InputArgument::REQUIRED, 'The fully qualified class name of the Model (e.g., App\\Models\\User).');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int {
        $this->bootstrap($input, $output);

        $className = (string) $input->getArgument('model');
        if (!class_exists($className)) {
            $output->writeln("<error>Model class '{$className}' not found.</error>");

            return self::CODE_ERROR;
        }

        $output->writeln("<info>Analyzing model: {$className}</info>");

        $tableName = MetadataCache::getTable($className);
        $columnsFromModel = MetadataCache::getColumnMap($className);

        $environment = $this->getManager()->getEnvironment($this->getConfig()->getDefaultEnvironment());
        $adapter = $environment->getAdapter();

        $tableExists = $adapter->hasTable($tableName);
        $dialect = $this->getDialect($adapter);

        if (!$tableExists) {
            [$upSql, $downSql] = $this->generateCreateTableSql($tableName, $columnsFromModel, $className, $dialect);
            $output->writeln("<comment>Table '{$tableName}' does not exist. Generating CREATE TABLE statement.</comment>");
            $migrationName = 'Create' . basename(str_replace('\\', '/', $className)) . 'Table';
        } else {
            [$upSql, $downSql] = $this->generateAlterTableSql($tableName, $columnsFromModel, $className, $adapter, $dialect, $output);
            $migrationName = 'Update' . basename(str_replace('\\', '/', $className)) . 'Table';
        }

        if ($upSql === '') {
            $output->writeln("<info>No database changes detected for model {$className}.</info>");

            return self::CODE_SUCCESS;
        }

        return $this->createMigrationFile($migrationName, $upSql, $downSql, $output);
    }

    /**
     * @param array<string, string> $columns
     * @return array{0: string, 1: string}
     */
    private function generateCreateTableSql(string $tableName, array $columns, string $className, DialectInterface $dialect): array {
        $q = static fn (string $id): string => $dialect->quoteIdentifier($id);
        $sql = "CREATE TABLE {$q($tableName)} (\n";

        foreach ($columns as $prop => $colName) {
            $definition = MetadataCache::getColumnType($className, $prop) ?? 'VARCHAR(255) NOT NULL';
            $sql .= "  {$q($colName)} {$definition},\n";
        }

        $primaryKeys = MetadataCache::getPrimaryKey($className);
        if ($primaryKeys !== []) {
            $pkCols = implode(', ', array_map($q, $primaryKeys));
            $sql .= "  PRIMARY KEY ({$pkCols}),\n";
        }

        $sql = rtrim($sql, ",\n") . "\n)" . $dialect->tableOptions() . ';';
        $downSql = "DROP TABLE {$q($tableName)};";

        return [$sql, $downSql];
    }

    /**
     * @param array<string, string> $modelColumns
     * @return array{0: string, 1: string}
     */
    private function generateAlterTableSql(
        string $tableName,
        array $modelColumns,
        string $className,
        AdapterInterface $adapter,
        DialectInterface $dialect,
        OutputInterface $output,
    ): array {
        $upClauses = [];
        $downClauses = [];

        $dbColumns = $adapter->getColumns($tableName);
        $dbColumnMap = [];
        foreach ($dbColumns as $col) {
            $dbColumnMap[$col->getName()] = $col;
        }

        $modelColumnMap = [];
        foreach ($modelColumns as $prop => $colName) {
            $modelColumnMap[$colName] = [
                'type' => MetadataCache::getColumnType($className, $prop) ?? 'VARCHAR(255) NOT NULL',
                'property' => $prop,
            ];
        }

        $primaryKeys = array_flip(MetadataCache::getPrimaryKey($className));
        $q = static fn (string $id): string => $dialect->quoteIdentifier($id);

        foreach ($modelColumnMap as $colName => $colDetails) {
            if (!isset($dbColumnMap[$colName])) {
                $upClauses[] = $dialect->addColumnSql($colName, $colDetails['type']);
                $downClauses[] = "DROP COLUMN {$q($colName)}";
                $output->writeln("  <fg=green>+ Adding column `{$colName}`</>");
                continue;
            }

            if (isset($primaryKeys[$colName])) {
                continue;
            }

            $dbColumn = $dbColumnMap[$colName];
            $modelDefinition = $colDetails['type'];
            $dbDefinition = $this->getDefinitionFromDbColumn($dbColumn);

            if ($this->normalizeDefinition($modelDefinition) !== $this->normalizeDefinition($dbDefinition)) {
                $upClauses[] = $dialect->modifyColumnSql($colName, $modelDefinition);
                $downClauses[] = $dialect->modifyColumnSql($colName, $dbDefinition);
                $output->writeln("  <fg=cyan>~ Modifying column `{$colName}`</>");
                $output->writeln("    <fg=cyan>  From: {$dbDefinition}</>");
                $output->writeln("    <fg=cyan>  To:   {$modelDefinition}</>");
            }
        }

        foreach (array_keys($dbColumnMap) as $colName) {
            if (!array_key_exists($colName, $modelColumnMap)) {
                $output->writeln("  <fg=yellow>- Column `{$colName}` exists in DB but not in Model. Consider creating a manual migration to drop it.</>");
            }
        }

        if ($upClauses === []) {
            return ['', ''];
        }

        $quotedTable = $q($tableName);
        $finalUpSql = "ALTER TABLE {$quotedTable} " . implode(', ', $upClauses) . ';';
        $finalDownSql = "ALTER TABLE {$quotedTable} " . implode(', ', array_reverse($downClauses)) . ';';

        return [$finalUpSql, $finalDownSql];
    }

    private function getDialect(AdapterInterface $adapter): DialectInterface {
        $driver = match ($adapter->getAdapterType()) {
            'pgsql', 'postgres' => DbDriver::PostgreSQL,
            'sqlsrv', 'mssql', 'sqlserver' => DbDriver::SQLServer,
            'sqlite' => DbDriver::SQLite,
            default => DbDriver::MySQL,
        };

        return DialectFactory::make($driver);
    }

    private function getDefinitionFromDbColumn(Column $column): string {
        $typeMap = [
            'string' => 'VARCHAR',
            'integer' => 'INT',
            'biginteger' => 'BIGINT',
            'text' => 'TEXT',
            'datetime' => 'DATETIME',
            'boolean' => 'TINYINT',
            'decimal' => 'DECIMAL',
            'float' => 'FLOAT',
            'date' => 'DATE',
            'time' => 'TIME',
            'timestamp' => 'TIMESTAMP',
            'blob' => 'BLOB',
        ];

        $colType = (string) $column->getType();
        $sqlType = $typeMap[$colType] ?? strtoupper($colType);

        if ($sqlType === 'TINYINT' && $column->getLimit() === 1) {
            // Omit (1) for booleans to stay consistent.
        } elseif ($column->getLimit() !== null) {
            $sqlType .= '(' . $column->getLimit() . ')';
        }

        $definition = $sqlType;

        if (!$column->isSigned() && in_array($colType, ['integer', 'biginteger'], true)) {
            $definition .= ' UNSIGNED';
        }

        $definition .= $column->isNull() ? ' NULL' : ' NOT NULL';

        $default = $column->getDefault();
        if ($default !== null) {
            $defaultStr = (string) $default;
            if (in_array(strtoupper($defaultStr), ['CURRENT_TIMESTAMP'], true)) {
                $definition .= " DEFAULT {$defaultStr}";
            } else {
                $definition .= " DEFAULT '{$defaultStr}'";
            }
        } elseif ($column->isNull()) {
            $definition .= ' DEFAULT NULL';
        }

        if ($column->isIdentity()) {
            $definition .= ' AUTO_INCREMENT';
        }

        return $definition;
    }

    private function normalizeDefinition(string $def): string {
        $def = strtoupper($def);
        $def = (string) preg_replace('/\s+/', ' ', $def);
        $def = str_replace([' (', ') '], ['(', ')'], $def);

        return trim($def);
    }

    private static function snakeCase(string $value): string {
        $snake = preg_replace('/(?<!^)[A-Z]/', '_$0', $value);

        return strtolower($snake ?? $value);
    }

    private function createMigrationFile(string $migrationName, string $upSql, string $downSql, OutputInterface $output): int {
        $path = $this->getConfig()->getMigrationPaths()[0];
        if (!is_dir($path)) {
            mkdir($path, 0755, true);
        }

        $filename = date('YmdHis') . '_' . ltrim(self::snakeCase($migrationName), '_') . '.php';
        $filepath = $path . DIRECTORY_SEPARATOR . $filename;

        $upSqlEscaped = addcslashes($upSql, '"\\$');
        $downSqlEscaped = addcslashes($downSql, '"\\$');

        $template = <<<PHP
<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

class {$migrationName} extends AbstractMigration {
    public function up(): void {
        \$this->execute("{$upSqlEscaped}");
    }

    public function down(): void {
        \$this->execute("{$downSqlEscaped}");
    }
}
PHP;
        if (file_put_contents($filepath, $template) === false) {
            throw new RuntimeException("Could not write migration file to {$filepath}");
        }

        $output->writeln("<info>Migration file created: {$filepath}</info>");

        return self::CODE_SUCCESS;
    }
}
