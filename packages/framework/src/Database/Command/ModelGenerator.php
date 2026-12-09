<?php

declare(strict_types=1);

namespace Mammu\Database\Command;

use Exception;
use Mammu\Database\PhinxCli;
use Phinx\Console\Command\AbstractCommand;
use Phinx\Db\Table\Column;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

class ModelGenerator extends AbstractCommand {
    public function __construct(
        private readonly ?string $projectRoot = null,
    ) {
        parent::__construct();
    }

    protected function configure(): void {
        parent::configure();

        $this
            ->setName('make:model-from-table')
            ->setDescription('Generates a Mammu Model (with PHP 8 Attributes) from a database table.')
            ->addArgument('table', InputArgument::REQUIRED, 'Database table name')
            ->addArgument('class', InputArgument::REQUIRED, 'Fully qualified model class name (e.g., App\\Models\\User)')
            ->setHelp('Generates a PHP Model using #[Table], #[Column], #[PrimaryKey], and other Mammu Model attributes.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int {
        $this->bootstrap($input, $output);

        $io = new SymfonyStyle($input, $output);
        $tableName = (string) $input->getArgument('table');
        $className = (string) $input->getArgument('class');

        try {
            $adapter = $this->getManager()
                ->getEnvironment($this->getConfig()->getDefaultEnvironment())
                ->getAdapter();

            $columns = $adapter->getColumns($tableName);

            if ($columns === []) {
                $io->error("Table '{$tableName}' not found in database.");

                return self::CODE_ERROR;
            }

            $modelCode = $this->generateModelCode($tableName, $className, $columns);
            $filePath = $this->getModelFilePath($className);

            $directory = dirname($filePath);
            if (!is_dir($directory)) {
                mkdir($directory, 0755, true);
            }

            if (file_put_contents($filePath, $modelCode) === false) {
                $io->error("Failed to write file: {$filePath}");

                return self::CODE_ERROR;
            }

            $io->success("Model generated successfully: {$filePath}");

            return self::CODE_SUCCESS;
        } catch (Exception $e) {
            $io->error('Error: ' . $e->getMessage());

            return self::CODE_ERROR;
        }
    }

    /**
     * Generates PHP Model code using PHP 8 Attributes.
     *
     * @param Column[] $columns
     */
    public function generateModelCode(string $tableName, string $className, array $columns): string {
        $namespace = $this->getNamespaceFromClassName($className);
        $shortName = $this->getShortClassName($className);

        $usedAttributes = ['Table', 'Column', 'PrimaryKey', 'Type'];
        $properties = [];

        foreach ($columns as $column) {
            $colName = $column->getName();
            $propName = $this->snakeToCamel($colName);
            $phpType = $this->mapColumnToPhpType($column);
            $sqlType = $this->mapColumnToSqlType($column);
            $lcName = strtolower($colName);

            $lines = [];

            if ($column->isIdentity()) {
                $lines[] = '    #[PrimaryKey]';
            }

            $lines[] = "    #[Column('{$colName}')]";
            $lines[] = "    #[Type('{$sqlType}')]";

            if (str_contains($lcName, 'created')) {
                $lines[] = '    #[ColumnCreatedDate]';
                $usedAttributes[] = 'ColumnCreatedDate';
            } elseif (str_contains($lcName, 'updated') || str_contains($lcName, 'modified')) {
                $lines[] = '    #[ColumnUpdatedDate]';
                $usedAttributes[] = 'ColumnUpdatedDate';
            }

            if (!$column->isNull()) {
                $lines[] = '    #[Nullable(false)]';
                $usedAttributes[] = 'Nullable';
            }

            $lines[] = "    public ?{$phpType} \${$propName} = null;";
            $properties[] = implode("\n", $lines);
        }

        $uses = implode(', ', array_unique($usedAttributes));
        $body = implode("\n\n", $properties);

        return <<<PHP
<?php

declare(strict_types=1);

namespace {$namespace};

use Mammu\Model\Model;
use Mammu\Model\Attributes\{{$uses}};

#[Table('{$tableName}')]
class {$shortName} extends Model {
{$body}
}
PHP;
    }

    public function snakeToCamel(string $snake): string {
        return lcfirst(str_replace('_', '', ucwords($snake, '_')));
    }

    public function mapColumnToPhpType(Column $column): string {
        $type = $column->getType();

        if ($type === 'boolean') {
            return 'bool';
        }
        if ($type === 'tinyinteger' && $column->getLimit() === 1) {
            return 'bool';
        }
        if (in_array($type, ['integer', 'biginteger', 'tinyinteger', 'smallinteger'], true)) {
            return 'int';
        }
        if (in_array($type, ['float', 'decimal', 'double'], true)) {
            return 'float';
        }

        return 'string';
    }

    public function mapColumnToSqlType(Column $column): string {
        $typeMap = [
            'string' => 'VARCHAR',
            'integer' => 'INT',
            'biginteger' => 'BIGINT',
            'tinyinteger' => 'TINYINT',
            'smallinteger' => 'SMALLINT',
            'boolean' => 'TINYINT(1)',
            'float' => 'FLOAT',
            'decimal' => 'DECIMAL',
            'double' => 'DOUBLE',
            'date' => 'DATE',
            'datetime' => 'DATETIME',
            'timestamp' => 'TIMESTAMP',
            'time' => 'TIME',
            'text' => 'TEXT',
            'uuid' => 'VARCHAR(36)',
            'json' => 'JSON',
            'blob' => 'BLOB',
        ];

        $colType = (string) $column->getType();
        $sqlBase = $typeMap[$colType] ?? strtoupper($colType);

        $noLimit = ['boolean', 'text', 'blob', 'json', 'date', 'datetime', 'timestamp', 'time'];
        if (!in_array($colType, $noLimit, true) && $column->getLimit() !== null && !str_contains($sqlBase, '(')) {
            $sqlBase .= '(' . $column->getLimit() . ')';
        }

        if (!$column->isSigned() && in_array($colType, ['integer', 'biginteger', 'tinyinteger', 'smallinteger'], true)) {
            $sqlBase .= ' UNSIGNED';
        }

        $sqlBase .= $column->isNull() ? ' NULL' : ' NOT NULL';

        if ($column->isIdentity()) {
            $sqlBase .= ' AUTO_INCREMENT';
        }

        return $sqlBase;
    }

    private function getNamespaceFromClassName(string $className): string {
        $parts = explode('\\', $className);
        array_pop($parts);

        return implode('\\', $parts);
    }

    private function getShortClassName(string $className): string {
        return basename(str_replace('\\', '/', $className));
    }

    private function getModelFilePath(string $className): string {
        $path = str_replace('\\', '/', $className);
        if (str_starts_with($path, 'App/')) {
            $path = substr($path, 4);
        }

        $root = $this->projectRoot ?? PhinxCli::projectRoot();

        return rtrim($root, '/\\') . '/app/models/' . $path . '.php';
    }
}
