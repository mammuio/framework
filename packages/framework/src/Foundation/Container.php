<?php

declare(strict_types=1);

namespace Mammu\Foundation;

use Mammu\Runtime\ResettableInterface;
use ReflectionClass;
use ReflectionNamedType;
use RuntimeException;

/**
 * Lightweight dependency injection container supporting transient, singleton, and request-scoped bindings.
 */
final class Container implements ResettableInterface {
    /** @var array<string, array{concrete: callable|string, scope: string}> */
    private array $bindings = [];

    /** @var array<string, object> */
    private array $singletons = [];

    /** @var array<string, object> */
    private array $scoped = [];

    /** @var array<string, true> */
    private array $resolving = [];

    /**
     * @param callable(self): object|class-string $concrete
     */
    public function bind(string $id, callable|string $concrete): void {
        $this->bindings[$id] = ['concrete' => $concrete, 'scope' => 'transient'];
    }

    /**
     * @param callable(self): object|class-string $concrete
     */
    public function singleton(string $id, callable|string $concrete): void {
        unset($this->singletons[$id], $this->scoped[$id]);
        $this->bindings[$id] = ['concrete' => $concrete, 'scope' => 'singleton'];
    }

    /**
     * @param callable(self): object|class-string $concrete
     */
    public function scoped(string $id, callable|string $concrete): void {
        unset($this->singletons[$id], $this->scoped[$id]);
        $this->bindings[$id] = ['concrete' => $concrete, 'scope' => 'scoped'];
    }

    public function instance(string $id, object $instance): void {
        $this->singletons[$id] = $instance;
    }

    public function has(string $id): bool {
        return isset($this->bindings[$id]) || isset($this->singletons[$id]) || isset($this->scoped[$id]);
    }

    /**
     * @template T of object
     * @param class-string<T>|string $id
     * @return ($id is class-string<T> ? T : object)
     */
    public function make(string $id): object {
        if (isset($this->singletons[$id])) {
            return $this->singletons[$id];
        }

        if (isset($this->scoped[$id])) {
            return $this->scoped[$id];
        }

        if (isset($this->resolving[$id])) {
            $chain = implode(' -> ', array_keys($this->resolving)) . ' -> ' . $id;
            throw new RuntimeException(sprintf('Circular dependency detected while resolving "%s": %s', $id, $chain));
        }

        $this->resolving[$id] = true;

        try {
            $binding = $this->bindings[$id] ?? null;
            if ($binding === null) {
                if (!class_exists($id)) {
                    throw new RuntimeException(sprintf('Service "%s" is not registered and class does not exist', $id));
                }

                return $this->autowire($id);
            }

            $concrete = $binding['concrete'];
            $instance = is_callable($concrete) ? $concrete($this) : $this->autowire($concrete);

            if (!is_object($instance)) {
                throw new RuntimeException(sprintf('Factory for "%s" must return an object', $id));
            }

            if ($binding['scope'] === 'singleton') {
                $this->singletons[$id] = $instance;
            } elseif ($binding['scope'] === 'scoped') {
                $this->scoped[$id] = $instance;
            }

            return $instance;
        } finally {
            unset($this->resolving[$id]);
        }
    }

    public function resetScoped(): void {
        foreach ($this->scoped as $service) {
            if ($service instanceof ResettableInterface) {
                $service->reset();
            }
        }

        $this->scoped = [];
    }

    public function reset(): void {
        $this->resetScoped();
    }

    private function autowire(string $className): object {
        if (!class_exists($className)) {
            throw new RuntimeException(sprintf('Class "%s" does not exist', $className));
        }

        $reflection = new ReflectionClass($className);
        if (!$reflection->isInstantiable()) {
            throw new RuntimeException(sprintf('Class "%s" is not instantiable', $className));
        }

        $constructor = $reflection->getConstructor();
        if ($constructor === null || $constructor->getNumberOfParameters() === 0) {
            return $reflection->newInstance();
        }

        $arguments = [];
        foreach ($constructor->getParameters() as $parameter) {
            $type = $parameter->getType();

            if ($type instanceof ReflectionNamedType && !$type->isBuiltin()) {
                /** @var class-string $dependencyName */
                $dependencyName = $type->getName();
                $arguments[] = $this->make($dependencyName);
                continue;
            }

            if ($parameter->isDefaultValueAvailable()) {
                $arguments[] = $parameter->getDefaultValue();
                continue;
            }

            throw new RuntimeException(sprintf(
                'Cannot resolve parameter "$%s" of "%s::__construct()"',
                $parameter->getName(),
                $className,
            ));
        }

        return $reflection->newInstanceArgs($arguments);
    }
}
