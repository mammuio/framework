<?php

declare(strict_types=1);

use PhpCsFixer\Config;
use PhpCsFixer\Finder;
use PhpCsFixer\Runner\Parallel\ParallelConfigFactory;

$candidateDirs = [
    __DIR__ . '/packages',
    __DIR__ . '/apps',
    __DIR__ . '/skeletons',
    __DIR__ . '/examples',
    __DIR__ . '/tests',
];

$existingDirs = array_values(array_filter($candidateDirs, static fn (string $dir): bool => is_dir($dir)));

$finder = Finder::create()
    ->in($existingDirs)
    ->append([__FILE__, __DIR__ . '/bin/framework'])
    ->exclude([
        '.old',
        'vendor',
    ])
    ->name('*.php')
    ->ignoreDotFiles(true)
    ->ignoreVCS(true);

return (new Config())
    ->setParallelConfig(ParallelConfigFactory::detect())
    ->setRiskyAllowed(false)
    ->setFinder($finder)
    ->setRules([
        '@PSR12' => true,
        'braces_position' => [
            'classes_opening_brace' => 'same_line',
            'functions_opening_brace' => 'same_line',
            'anonymous_classes_opening_brace' => 'same_line',
            'anonymous_functions_opening_brace' => 'same_line',
            'control_structures_opening_brace' => 'same_line',
            'allow_single_line_empty_anonymous_classes' => true,
            'allow_single_line_anonymous_functions' => true,
        ],
        'single_quote' => true,
        'trailing_comma_in_multiline' => [
            'elements' => ['arrays', 'arguments', 'parameters'],
        ],
        'no_unused_imports' => true,
        'ordered_imports' => [
            'sort_algorithm' => 'alpha',
        ],
        'global_namespace_import' => [
            'import_classes' => true,
            'import_constants' => false,
            'import_functions' => false,
        ],
        'fully_qualified_strict_types' => [
            'import_symbols' => true,
        ],
        'no_trailing_whitespace' => true,
        'single_blank_line_at_eof' => true,
        'line_ending' => true,
        'indentation_type' => true,
        'no_closing_tag' => true,
        'binary_operator_spaces' => [
            'default' => 'single_space',
        ],
    ]);
