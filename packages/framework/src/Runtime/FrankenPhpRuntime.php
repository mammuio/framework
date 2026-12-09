<?php

declare(strict_types=1);

namespace Mammu\Runtime;

use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * FrankenPHP worker-mode adapter executing requests in a bounded loop with explicit worker retirement on cleanup failures.
 */
final class FrankenPhpRuntime {
    /**
     * @param callable(Application): mixed $handler
     * @param callable(array{body: string, status: int, headers: array<string, string>}): void|null $emitter
     */
    public function run(
        Application $application,
        callable $handler,
        int $maxRequests = 500,
        ?callable $emitter = null,
    ): void {
        if ($maxRequests < 0) {
            throw new InvalidArgumentException('maxRequests must be zero or positive');
        }

        if (!function_exists('frankenphp_handle_request')) {
            throw new RuntimeException('This adapter requires FrankenPHP Worker Mode');
        }

        $application->warmup();
        $retire = false;

        $callback = static function () use ($application, $handler, $emitter, &$retire): void {
            try {
                $application->run($handler, $emitter);
            } catch (Throwable $e) {
                // Retire the worker so incomplete state never serves another request or crosses the C boundary.
                $retire = true;
                error_log('[Mammu] Worker retired: ' . $e::class);
            }
        };

        for ($count = 0; $maxRequests === 0 || $count < $maxRequests; $count++) {
            $keepRunning = \frankenphp_handle_request($callback);
            gc_collect_cycles();

            if ($retire || !$keepRunning) {
                break;
            }
        }
    }
}
