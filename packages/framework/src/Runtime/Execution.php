<?php

declare(strict_types=1);

namespace Mammu\Runtime;

use LogicException;
use RuntimeException;
use Throwable;

/**
 * Shared synchronous execution boundary ensuring deterministic cleanup across requests, CLI commands, and jobs.
 */
final class Execution {
    private static bool $active = false;
    private static ?self $current = null;

    /** @var array<int, ResettableInterface> */
    private array $resettables = [];

    /** @var array<int, ResettableInterface> */
    private array $scopedResettables = [];

    /** @var list<callable(): void> */
    private array $beforeHooks = [];

    /** @var list<callable(): void> */
    private array $afterHooks = [];

    public static function current(): ?self {
        return self::$current;
    }

    public function registerResettable(ResettableInterface $service): void {
        $this->resettables[spl_object_id($service)] = $service;
    }

    /**
     * Registers a resettable service only for the active execution without retaining it across worker cycles.
     */
    public function registerScopedResettable(ResettableInterface $service): void {
        if (self::$current !== $this) {
            throw new LogicException('Scoped resettable registration requires an active execution');
        }

        $this->scopedResettables[spl_object_id($service)] = $service;
    }

    /**
     * @param callable(): void $hook
     */
    public function registerBeforeHook(callable $hook): void {
        $this->beforeHooks[] = $hook;
    }

    /**
     * @param callable(): void $hook
     */
    public function registerAfterHook(callable $hook): void {
        $this->afterHooks[] = $hook;
    }

    /**
     * Runs `$handler` inside an isolated execution boundary and guarantees cleanup.
     * Failures in cleanup raise a RuntimeException so persistent workers retire cleanly.
     *
     * @template T
     * @param callable(): T $handler
     * @param callable(): void|null $cleanup
     * @return T
     */
    public function run(callable $handler, ?callable $cleanup = null, bool $runBeforeHooks = true): mixed {
        if (self::$active || RequestScope::active()) {
            throw new LogicException('An execution is already active in this worker');
        }

        self::$active = true;
        self::$current = $this;
        $environment = $_ENV;
        $failure = null;

        try {
            if ($runBeforeHooks) {
                foreach ($this->beforeHooks as $hook) {
                    $hook();
                }
            }

            return $handler();
        } finally {
            foreach ($this->resettables + $this->scopedResettables as $service) {
                try {
                    $service->reset();
                } catch (Throwable $e) {
                    $failure ??= $e;
                }
            }

            foreach ($this->afterHooks as $hook) {
                try {
                    $hook();
                } catch (Throwable $e) {
                    $failure ??= $e;
                }
            }

            try {
                if ($cleanup !== null) {
                    $cleanup();
                }
            } catch (Throwable $e) {
                $failure ??= $e;
            } finally {
                $_ENV = $environment;
                self::$active = false;
                self::$current = null;
                $this->scopedResettables = [];
            }

            if ($failure !== null) {
                throw new RuntimeException('Worker state could not be cleaned up', 0, $failure);
            }
        }
    }
}
