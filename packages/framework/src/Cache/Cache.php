<?php

declare(strict_types=1);

namespace Mammu\Cache;

use DateInterval;
use InvalidArgumentException as StdInvalidArgumentException;
use Mammu\Monitor\Monitor;
use Mammu\Runtime\ResettableInterface;
use Psr\SimpleCache\CacheInterface;
use RuntimeException;
use stdClass;
use Symfony\Component\Cache\Exception\InvalidArgumentException;
use Symfony\Component\Lock\LockFactory;
use Throwable;

/**
 * PSR-16 cache with explicit remember() locking; no singleton or driver fallback.
 */
final class Cache implements CacheInterface, ResettableInterface {
    public function __construct(
        private readonly CacheInterface $storage,
        private readonly LockFactory $locks,
        private readonly string $namespace,
        private readonly bool $executionScoped = false,
        private readonly ?Monitor $monitor = null,
    ) {
    }

    public function get(string $key, mixed $default = null): mixed {
        $this->assertValidKey($key);
        $missing = new stdClass();
        $start = hrtime(true);
        $value = $this->storage->get($key, $missing);
        $this->monitor?->external(
            'cache',
            $this->namespace . ($value === $missing ? '.miss' : '.hit'),
            (hrtime(true) - $start) / 1e6,
            200,
        );

        return $value === $missing ? $default : $value;
    }

    public function set(string $key, mixed $value, null|int|DateInterval $ttl = null): bool {
        $this->assertValidKey($key);

        return $this->storage->set($key, $value, $ttl);
    }

    public function delete(string $key): bool {
        $this->assertValidKey($key);

        return $this->storage->delete($key);
    }

    public function clear(): bool {
        return $this->storage->clear();
    }

    public function has(string $key): bool {
        $this->assertValidKey($key);

        return $this->storage->has($key);
    }

    /**
     * @param iterable<string> $keys
     *
     * @return array<string, mixed>
     */
    public function getMultiple(iterable $keys, mixed $default = null): iterable {
        $result = [];
        foreach ($this->validateKeys($keys) as $key) {
            $result[$key] = $this->get($key, $default);
        }

        return $result;
    }

    /**
     * @param iterable<mixed, mixed> $values
     */
    public function setMultiple(iterable $values, null|int|DateInterval $ttl = null): bool {
        $entries = [];
        foreach ($values as $key => $value) {
            // PHP converts numeric array keys to int.
            $stringKey = (string) $key;
            $this->assertValidKey($stringKey);
            $entries[$stringKey] = $value;
        }

        $ok = true;
        foreach ($entries as $key => $value) {
            $ok = $this->set((string) $key, $value, $ttl) && $ok;
        }

        return $ok;
    }

    /**
     * @param iterable<string> $keys
     */
    public function deleteMultiple(iterable $keys): bool {
        $ok = true;
        foreach ($this->validateKeys($keys) as $key) {
            $ok = $this->delete($key) && $ok;
        }

        return $ok;
    }

    /**
     * Lock does not protect domain side effects. The producer must be pure and fit within the lease.
     */
    public function remember(
        string $key,
        callable $producer,
        null|int|DateInterval $ttl = null,
        float $lockSeconds = 30,
        float $waitSeconds = 5,
        int $staleSeconds = 0,
    ): mixed {
        $this->assertValidKey($key);
        if (!is_finite($lockSeconds) || $lockSeconds < 1 || !is_finite($waitSeconds) || $waitSeconds < 0 || $staleSeconds < 0) {
            throw new StdInvalidArgumentException('Finite lease >= 1, wait >= 0 and stale >= 0 are required.');
        }
        if ($staleSeconds > 0 && !is_int($ttl)) {
            throw new StdInvalidArgumentException('Stale fallback requires an integer ttl.');
        }

        $missing = new stdClass();
        $value = $this->get($key, $missing);
        if ($value !== $missing) {
            return $value;
        }

        $lock = $this->locks->createLock('psf.cache.' . $this->namespace . '.' . hash('sha256', $key), $lockSeconds);
        $deadline = hrtime(true) + (int) ($waitSeconds * 1e9);
        while (!$lock->acquire()) {
            if (hrtime(true) >= $deadline) {
                throw new RuntimeException('Cache lock wait timeout exceeded.');
            }
            usleep(10000);
        }

        try {
            $value = $this->get($key, $missing);
            if ($value !== $missing) {
                return $value;
            }

            try {
                $value = $producer();
            } catch (Throwable $failure) {
                $old = $staleSeconds > 0 ? $this->storage->get($key . '.stale', $missing) : $missing;
                if ($old === $missing) {
                    throw $failure;
                }
                $this->monitor?->external('cache', $this->namespace . '.stale', 0.0, 200);

                return $old;
            }
            if ($lock->isExpired() || !$lock->isAcquired()) {
                throw new RuntimeException('Cache lease lost during production.');
            }
            if (!$this->set($key, $value, $ttl)) {
                throw new RuntimeException('Failed to write cache entry.');
            }
            if ($staleSeconds > 0) {
                // Last known good copy, outliving the fresh entry so a failing producer can still be served.
                $this->storage->set($key . '.stale', $value, (int) $ttl + $staleSeconds);
            }

            return $value;
        } finally {
            $lock->release();
        }
    }

    /**
     * Stores the value only when the key is absent. Atomic across processes through the lock store.
     */
    public function add(string $key, mixed $value, null|int|DateInterval $ttl = null): bool {
        $this->assertValidKey($key);

        return $this->exclusive($key, fn (): bool => !$this->storage->has($key) && $this->storage->set($key, $value, $ttl));
    }

    /**
     * Reads and deletes in one atomic step (one-time codes). Returns $default when absent or already consumed.
     */
    public function pull(string $key, mixed $default = null): mixed {
        $this->assertValidKey($key);

        return $this->exclusive($key, function () use ($key, $default): mixed {
            $missing = new stdClass();
            $value = $this->storage->get($key, $missing);
            if ($value === $missing) {
                return $default;
            }
            $this->storage->delete($key);

            return $value;
        });
    }

    /**
     * Fixed-window counter: the window starts at the first hit and the entry expires with it. Atomic across processes.
     * Returns the count including this hit.
     */
    public function increment(string $key, int $windowSeconds, int $by = 1): int {
        $this->assertValidKey($key);
        if ($windowSeconds < 1 || $by < 1) {
            throw new StdInvalidArgumentException('Window and step must be >= 1.');
        }

        return $this->exclusive($key, function () use ($key, $windowSeconds, $by): int {
            $now = time();
            $entry = $this->storage->get($key);
            if (!is_array($entry) || !is_int($entry['expires'] ?? null) || $entry['expires'] <= $now) {
                $entry = ['count' => 0, 'expires' => $now + $windowSeconds];
            }
            $entry['count'] = (int) ($entry['count'] ?? 0) + $by;
            $this->storage->set($key, $entry, max(1, $entry['expires'] - $now));

            return $entry['count'];
        });
    }

    /**
     * Current version token of a group (changes on bump()). Use defaultTtl 0 (or longer than the longest item) so the
     * token never expires before the items keyed with it.
     */
    public function version(string $group): string {
        $token = $this->get('version.' . $group, '0');

        return is_string($token) ? $token : '0';
    }

    /**
     * Invalidates every entry built with versioned($group, ...) in all processes sharing the store; old entries age out.
     */
    public function bump(string $group): void {
        $this->assertValidKey('version.' . $group);
        if (!$this->storage->set('version.' . $group, bin2hex(random_bytes(8)))) {
            throw new RuntimeException('Failed to bump cache version.');
        }
    }

    /**
     * Key for a group entry that bump($group) invalidates.
     */
    public function versioned(string $group, string $key): string {
        return $group . '.v' . $this->version($group) . '.' . $key;
    }

    /**
     * Register in Execution/Application for execution-scoped Array cache.
     */
    public function reset(): void {
        if ($this->executionScoped && !$this->clear()) {
            throw new RuntimeException('Failed to clear execution-scoped cache.');
        }
    }

    /**
     * @template T
     *
     * @param callable(): T $operation
     *
     * @return T
     */
    private function exclusive(string $key, callable $operation): mixed {
        $lock = $this->locks->createLock('psf.cache.op.' . $this->namespace . '.' . hash('sha256', $key), 5);
        $deadline = hrtime(true) + 2_000_000_000;
        while (!$lock->acquire()) {
            if (hrtime(true) >= $deadline) {
                throw new RuntimeException('Cache lock wait timeout exceeded.');
            }
            usleep(5000);
        }

        try {
            return $operation();
        } finally {
            $lock->release();
        }
    }

    private function assertValidKey(string $key): void {
        if ($key === '' || preg_match('/[{}()\/\\\\@:]/', $key) === 1) {
            throw new InvalidArgumentException('Cache key is empty or contains PSR-16 reserved characters.');
        }
    }

    /**
     * @param iterable<mixed> $keys
     *
     * @return list<string>
     */
    private function validateKeys(iterable $keys): array {
        $result = [];
        foreach ($keys as $key) {
            if (!is_string($key)) {
                throw new InvalidArgumentException('Cache key must be a string.');
            }
            $this->assertValidKey($key);
            $result[] = $key;
        }

        return $result;
    }
}
