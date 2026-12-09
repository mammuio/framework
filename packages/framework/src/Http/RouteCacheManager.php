<?php

declare(strict_types=1);

namespace Mammu\Http;

use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;
use ReflectionMethod;
use SplFileInfo;

final class RouteCacheManager {
    private string $key;

    /**
     * @param list<string> $scanDirs
     */
    public function __construct(
        private readonly array $scanDirs = [],
        private readonly string $appEnv = 'dev',
        string $rootPath = '',
        private readonly string $strategy = 'apcu',
    ) {
        $this->key = 'px_routes_v1_' . substr(md5($rootPath . '|' . implode('|', $this->scanDirs)), 0, 12);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function getRoutes(): array {
        if ($this->strategy === '' || ($this->strategy === 'apcu' && (!extension_loaded('apcu') || !apcu_enabled()))) {
            return $this->generateRoutesFromFiles();
        }

        $cacheKey = $this->getCacheKey();
        $success = false;
        $routes = apcu_fetch($cacheKey, $success);

        if ($success === true && is_array($routes)) {
            /** @var list<array<string, mixed>> $routes */
            return $routes;
        }

        $routes = $this->generateRoutesFromFiles();
        apcu_store($cacheKey, $routes, 3600);

        return $routes;
    }

    public function clear(): bool {
        if (!extension_loaded('apcu') || !apcu_enabled()) {
            return false;
        }

        return apcu_delete($this->getCacheKey());
    }

    private function getCacheKey(): string {
        if ($this->appEnv === 'prd') {
            return $this->key;
        }

        $fileInfo = [];
        foreach ($this->scanDirs as $dir) {
            if (!is_dir($dir)) {
                continue;
            }

            $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir));
            foreach ($iterator as $file) {
                if (!$file instanceof SplFileInfo || $file->getExtension() !== 'php') {
                    continue;
                }
                $fileInfo[$file->getPathname()] = $file->getMTime();
            }
        }

        $encoded = json_encode($fileInfo);

        return 'dev_routes_' . md5($encoded !== false ? $encoded : '');
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function generateRoutesFromFiles(): array {
        $routes = [];
        foreach ($this->scanDirs as $dir) {
            if (!is_dir($dir)) {
                continue;
            }

            $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir));
            foreach ($iterator as $file) {
                if (!$file instanceof SplFileInfo || $file->getExtension() !== 'php') {
                    continue;
                }

                $methods = $this->getMethodsFromFile($file->getPathname());
                if ($methods !== []) {
                    $routes = array_merge($routes, $methods);
                }
            }
        }

        return $routes;
    }

    /**
     * Extracts namespace and first declared class via tokens without executing arbitrary expressions.
     *
     * @return array{0: string, 1: string}
     */
    private function parseNamespaceAndClass(string $code): array {
        $namespace = '';
        $className = '';
        $tokens = token_get_all($code);
        $count = count($tokens);

        for ($i = 0; $i < $count; $i++) {
            $token = $tokens[$i];
            if (!is_array($token)) {
                continue;
            }

            if ($token[0] === T_NAMESPACE && $namespace === '') {
                for ($j = $i + 1; $j < $count; $j++) {
                    $next = $tokens[$j];
                    if (is_array($next) && in_array($next[0], [T_STRING, T_NAME_QUALIFIED], true)) {
                        $namespace = $next[1];
                        break;
                    }
                    if ($next === ';' || $next === '{') {
                        break;
                    }
                }
            }

            if ($token[0] === T_CLASS) {
                $prev = $this->previousSignificantToken($tokens, $i);
                if ($prev !== null && ($prev[0] === T_DOUBLE_COLON || $prev[0] === T_NEW)) {
                    continue;
                }

                for ($j = $i + 1; $j < $count; $j++) {
                    $next = $tokens[$j];
                    if (is_array($next) && $next[0] === T_STRING) {
                        $className = $next[1];
                        break 2;
                    }
                    if (is_array($next) && in_array($next[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                        continue;
                    }
                    break;
                }
            }
        }

        return [$namespace, $className];
    }

    /**
     * @param list<array{0: int, 1: string, 2: int}|string> $tokens
     * @return array{0: int|null, 1: string}|null
     */
    private function previousSignificantToken(array $tokens, int $index): ?array {
        for ($i = $index - 1; $i >= 0; $i--) {
            $token = $tokens[$i];
            if (is_array($token) && in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }

            return is_array($token) ? [$token[0], $token[1]] : [null, $token];
        }

        return null;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function getMethodsFromFile(string $file): array {
        $content = file_get_contents($file);
        if ($content === false) {
            return [];
        }

        [$namespace, $className] = $this->parseNamespaceAndClass($content);

        if ($namespace === '' || $className === '') {
            return [];
        }

        /** @var class-string $fullClassName */
        $fullClassName = $namespace . '\\' . $className;
        if (!class_exists($fullClassName)) {
            require_once $file;
        }

        if (!class_exists($fullClassName)) {
            return [];
        }

        $reflectionClass = new ReflectionClass($fullClassName);
        $methodsMap = [];

        foreach ($reflectionClass->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
            if ($method->getDeclaringClass()->getName() !== $fullClassName) {
                continue;
            }

            $attributes = $method->getAttributes(Router::class);
            if ($attributes !== []) {
                $methodsMap[] = [
                    'class' => $fullClassName,
                    'name' => $method->getName(),
                    'attributes' => [
                        'name' => $attributes[0]->getName(),
                        'arguments' => $attributes[0]->getArguments(),
                    ],
                ];
            }
        }

        return $methodsMap;
    }
}
