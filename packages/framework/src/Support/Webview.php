<?php

declare(strict_types=1);

namespace Mammu\Support;

use InvalidArgumentException;
use RuntimeException;

/** Trusted PHP templates; create per request when template data contains request state. */
final class Webview {
    private readonly string $root;

    public function __construct(string $path, string $template) {
        $root = realpath($path . '/' . $template);
        if ($root === false || !is_dir($root)) {
            throw new InvalidArgumentException('Webview template directory does not exist.');
        }
        $this->root = $root;
    }

    /**
     * @param list<string>|false $css
     * @param list<string>|false $javascript
     * @param array<string, mixed> $data
     * @param array<string, mixed> $html
     */
    public function renderize(
        string $title = '',
        string $view = '',
        bool $precontent = true,
        array|false $css = false,
        array|false $javascript = false,
        array $data = [],
        array $html = [],
    ): string {
        $themeAssets = [];
        if (is_file($this->root . '/ThemeAssets.php')) {
            $themeAssets = (static fn (string $path): mixed => require $path)($this->resolve('ThemeAssets.php'));
            if (!is_array($themeAssets)) {
                throw new RuntimeException('ThemeAssets.php must return an array.');
            }
        }
        $html = array_merge($themeAssets['html'] ?? [], $html);
        $escape = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $output = '<!DOCTYPE html><html lang="' . $escape((string) ($html['lang'] ?? 'pt-br'))
            . '"><head><meta charset="' . $escape((string) ($html['charset'] ?? 'UTF-8')) . '"><title>'
            . $escape($title) . '</title>' . implode('', $html['head'] ?? []);
        foreach (array_merge($themeAssets['css'] ?? [], $css ?: []) as $file) {
            $output .= '<link href="' . $escape($file) . '" rel="stylesheet" type="text/css">';
        }
        if (isset($html['favicon'])) {
            $output .= '<link href="' . $escape($html['favicon']) . '" rel="shortcut icon" type="image/x-icon">';
        }
        $content = $view === '' ? '' : $this->capture($this->resolve('pages/' . $view . '.php'), $data);
        if ($precontent && isset($themeAssets['precontent'])) {
            $wrapper = (string) $themeAssets['precontent'];
            if (str_starts_with($wrapper, $this->root . '/')) {
                $wrapper = substr($wrapper, strlen($this->root) + 1);
            }
            $content = str_replace('---CONTENT---', $content, $this->capture($this->resolve($wrapper), $data));
        }
        $output .= '</head><body><noscript><p>JavaScript is disabled.</p></noscript>' . $content;
        foreach (array_merge($themeAssets['js'] ?? [], $javascript ?: []) as $file) {
            $output .= '<script src="' . $escape($file) . '"></script>';
        }

        return $output . '</body></html>';
    }

    private function resolve(string $relative): string {
        $path = realpath($this->root . '/' . $relative);
        if ($path === false || !is_file($path) || !str_starts_with($path, $this->root . '/')) {
            throw new InvalidArgumentException('View must resolve to a file inside the template directory.');
        }

        return $path;
    }

    /** @param array<string, mixed> $data */
    private function capture(string $path, array $data): string {
        $level = ob_get_level();
        ob_start();
        try {
            (static function (string $path, array $data): void {
                require $path;
            })($path, $data);

            return (string) ob_get_contents();
        } finally {
            while (ob_get_level() > $level) {
                ob_end_clean();
            }
        }
    }
}
