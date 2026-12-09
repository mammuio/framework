<?php

declare(strict_types=1);

namespace Mammu\Database\Command;

use Exception;
use Mammu\Model\MetadataCache;
use Phinx\Console\Command\AbstractCommand;
use Phinx\Db\Table\Column;
use ReflectionException;
use ReflectionNamedType;
use ReflectionProperty;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

class TableAnalyzer extends AbstractCommand {
    protected function configure(): void {
        parent::configure();

        $this
            ->setName('analyze:table-vs-model')
            ->setDescription('Analyzes a database table and compares it with an existing Model.')
            ->addArgument('table', InputArgument::REQUIRED, 'Database table name')
            ->addArgument('model', InputArgument::REQUIRED, 'Fully qualified model class name (e.g., App\\Models\\User)')
            ->addOption('output', 'o', InputOption::VALUE_OPTIONAL, 'Output file path to save the report', null)
            ->setHelp('Analyzes a database table and compares it with an existing PHP Model, identifying differences and suggesting fixes.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int {
        $this->bootstrap($input, $output);

        $io = new SymfonyStyle($input, $output);
        $tableName = (string) $input->getArgument('table');
        $modelClass = (string) $input->getArgument('model');
        $outputFile = $input->getOption('output');

        try {
            $config = $this->getConfig();
            $environment = $this->getManager()->getEnvironment($config->getDefaultEnvironment());
            $adapter = $environment->getAdapter();

            $tableColumns = $adapter->getColumns($tableName);
            if ($tableColumns === []) {
                $io->error("Table '{$tableName}' not found in database.");

                return self::CODE_ERROR;
            }

            $modelColumns = $this->getModelColumns($modelClass);
            $analysis = $this->analyzeDifferences($tableColumns, $modelColumns, $tableName, $modelClass);

            $this->displayReport($io, $analysis);

            if (is_string($outputFile) && $outputFile !== '') {
                $this->saveReport($outputFile, $analysis);
                $io->success("Report saved to: {$outputFile}");
            }

            return self::CODE_SUCCESS;
        } catch (Exception $e) {
            $io->error('Error: ' . $e->getMessage());

            return self::CODE_ERROR;
        }
    }

    /**
     * @return array<string, array{name: string, property: string, type: string, null: bool}>
     */
    private function getModelColumns(string $modelClass): array {
        if (!class_exists($modelClass)) {
            throw new Exception("Class '{$modelClass}' not found.");
        }

        $columnMap = MetadataCache::getColumnMap($modelClass);
        if ($columnMap === []) {
            throw new Exception("Model '{$modelClass}' has no #[Column] attributes; verify it is a valid Mammu Model.");
        }

        $columns = [];
        foreach ($columnMap as $propName => $colName) {
            $columns[$colName] = [
                'name' => $colName,
                'property' => $propName,
                'type' => $this->getPropertyPhpType($modelClass, $propName),
                'null' => MetadataCache::isNullable($modelClass, $propName),
            ];
        }

        return $columns;
    }

    private function getPropertyPhpType(string $modelClass, string $propName): string {
        try {
            if (!class_exists($modelClass)) {
                return 'string';
            }
            $prop = new ReflectionProperty($modelClass, $propName);
            $type = $prop->getType();
            if ($type instanceof ReflectionNamedType) {
                return $type->getName();
            }
        } catch (ReflectionException) {
            // Fallback to string.
        }

        return 'string';
    }

    /**
     * @param Column[] $tableColumns
     * @param array<string, array{name: string, property: string, type: string, null: bool}> $modelColumns
     * @return array{
     *     table_name: string,
     *     model_class: string,
     *     missing_in_model: list<array{name: string, type: string, null: bool}>,
     *     missing_in_table: list<array{name: string, property: string, type: string}>,
     *     type_mismatches: list<array{name: string, property: string, table_type: string, model_type: string, suggested_type: string}>,
     *     suggestions: list<string>
     * }
     */
    private function analyzeDifferences(array $tableColumns, array $modelColumns, string $tableName, string $modelClass): array {
        $analysis = [
            'table_name' => $tableName,
            'model_class' => $modelClass,
            'missing_in_model' => [],
            'missing_in_table' => [],
            'type_mismatches' => [],
            'suggestions' => [],
        ];

        $dbColumnsByName = [];
        foreach ($tableColumns as $col) {
            $dbColumnsByName[$col->getName()] = $col;
        }

        foreach ($dbColumnsByName as $colName => $col) {
            if (!isset($modelColumns[$colName])) {
                $analysis['missing_in_model'][] = [
                    'name' => $colName,
                    'type' => (string) $col->getType(),
                    'null' => $col->isNull(),
                ];
            }
        }

        foreach ($modelColumns as $colName => $modelCol) {
            if (!isset($dbColumnsByName[$colName])) {
                $analysis['missing_in_table'][] = [
                    'name' => $colName,
                    'property' => $modelCol['property'],
                    'type' => $modelCol['type'],
                ];
            }
        }

        foreach ($modelColumns as $colName => $modelCol) {
            if (!isset($dbColumnsByName[$colName])) {
                continue;
            }

            $dbCol = $dbColumnsByName[$colName];
            $tablePhpType = $this->mapDatabaseTypeToPhpType((string) $dbCol->getType());
            $modelPhpType = $modelCol['type'];

            if ($tablePhpType !== $modelPhpType) {
                $analysis['type_mismatches'][] = [
                    'name' => $colName,
                    'property' => $modelCol['property'],
                    'table_type' => (string) $dbCol->getType(),
                    'model_type' => $modelPhpType,
                    'suggested_type' => $tablePhpType,
                ];
            }
        }

        $analysis['suggestions'] = $this->generateSuggestions($analysis);

        return $analysis;
    }

    private function mapDatabaseTypeToPhpType(string $databaseType): string {
        $type = strtolower($databaseType);

        if (str_contains($type, 'int')) {
            return 'int';
        }
        if (str_contains($type, 'decimal') || str_contains($type, 'float') || str_contains($type, 'double')) {
            return 'float';
        }
        if (str_contains($type, 'bool')) {
            return 'bool';
        }

        return 'string';
    }

    /**
     * @param array{
     *     missing_in_model: list<array{name: string, type: string, null: bool}>,
     *     type_mismatches: list<array{name: string, property: string, table_type: string, model_type: string, suggested_type: string}>
     * } $analysis
     * @return list<string>
     */
    private function generateSuggestions(array $analysis): array {
        $suggestions = [];

        if ($analysis['missing_in_model'] !== []) {
            $suggestions[] = '// Add the following properties to the model:';
            foreach ($analysis['missing_in_model'] as $column) {
                $type = $this->mapDatabaseTypeToPhpType($column['type']);
                $nullable = $column['null'] ? '?' : '';
                $suggestions[] = "public {$nullable}{$type} \${$column['name']};";
            }
        }

        if ($analysis['type_mismatches'] !== []) {
            $suggestions[] = '// Fix the types of the following properties:';
            foreach ($analysis['type_mismatches'] as $mismatch) {
                $suggestions[] = "// {$mismatch['name']}: change from '{$mismatch['model_type']}' to '{$mismatch['suggested_type']}'";
            }
        }

        return $suggestions;
    }

    /**
     * @param array{
     *     table_name: string,
     *     model_class: string,
     *     missing_in_model: list<array{name: string, type: string, null: bool}>,
     *     missing_in_table: list<array{name: string, property: string, type: string}>,
     *     type_mismatches: list<array{name: string, property: string, table_type: string, model_type: string, suggested_type: string}>,
     *     suggestions: list<string>
     * } $analysis
     */
    private function displayReport(SymfonyStyle $io, array $analysis): void {
        $io->title("Analysis: {$analysis['table_name']} vs {$analysis['model_class']}");

        if ($analysis['missing_in_model'] !== []) {
            $io->section('Columns missing in model:');
            foreach ($analysis['missing_in_model'] as $column) {
                $io->text("• {$column['name']} ({$column['type']})");
            }
        }

        if ($analysis['missing_in_table'] !== []) {
            $io->section('Columns missing in table:');
            foreach ($analysis['missing_in_table'] as $column) {
                $io->text("• {$column['name']} ({$column['type']})");
            }
        }

        if ($analysis['type_mismatches'] !== []) {
            $io->section('Type mismatches:');
            foreach ($analysis['type_mismatches'] as $mismatch) {
                $io->text("• {$mismatch['name']}: table={$mismatch['table_type']}, model={$mismatch['model_type']}");
            }
        }

        if ($analysis['suggestions'] !== []) {
            $io->section('Suggestions:');
            foreach ($analysis['suggestions'] as $suggestion) {
                $io->text($suggestion);
            }
        }

        $totalIssues = count($analysis['missing_in_model'])
            + count($analysis['missing_in_table'])
            + count($analysis['type_mismatches']);

        if ($totalIssues === 0) {
            $io->success('No differences found. Table and model are in sync.');
        } else {
            $io->warning("Found {$totalIssues} difference(s) between table and model.");
        }
    }

    /**
     * @param array{
     *     table_name: string,
     *     model_class: string,
     *     missing_in_model: list<array{name: string, type: string, null: bool}>,
     *     missing_in_table: list<array{name: string, property: string, type: string}>,
     *     type_mismatches: list<array{name: string, property: string, table_type: string, model_type: string, suggested_type: string}>,
     *     suggestions: list<string>
     * } $analysis
     */
    private function saveReport(string $filename, array $analysis): void {
        $content = "# Analysis Report: {$analysis['table_name']} vs {$analysis['model_class']}\n\n";

        if ($analysis['missing_in_model'] !== []) {
            $content .= "## Columns missing in model:\n";
            foreach ($analysis['missing_in_model'] as $column) {
                $content .= "- {$column['name']} ({$column['type']})\n";
            }
            $content .= "\n";
        }

        if ($analysis['missing_in_table'] !== []) {
            $content .= "## Columns missing in table:\n";
            foreach ($analysis['missing_in_table'] as $column) {
                $content .= "- {$column['name']} ({$column['type']})\n";
            }
            $content .= "\n";
        }

        if ($analysis['type_mismatches'] !== []) {
            $content .= "## Type mismatches:\n";
            foreach ($analysis['type_mismatches'] as $mismatch) {
                $content .= "- {$mismatch['name']}: table={$mismatch['table_type']}, model={$mismatch['model_type']}\n";
            }
            $content .= "\n";
        }

        if ($analysis['suggestions'] !== []) {
            $content .= "## Suggestions:\n```php\n" . implode("\n", $analysis['suggestions']) . "\n```\n";
        }

        file_put_contents($filename, $content);
    }
}
