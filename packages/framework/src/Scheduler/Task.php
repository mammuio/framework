<?php

declare(strict_types=1);

namespace Mammu\Scheduler;

use DateTimeImmutable;
use InvalidArgumentException;
use Mammu\Queue\Config as QueueConfig;
use Mammu\Queue\Payload;

/**
 * Code-defined task: a version describes a single schedule/payload contract.
 */
final class Task {
    /** @var array<string, mixed> */
    public readonly array $payload;

    /**
     * @param array<string, mixed> $payload
     * @param list<string> $tags
     * @param list<string> $dependencies
     */
    public function __construct(
        public readonly string $id,
        public readonly int $version,
        public readonly Schedule $schedule,
        public readonly string $job,
        array $payload = [],
        public readonly int $jobVersion = 1,
        public readonly string $queue = 'default',
        public readonly int $priority = 0,
        public readonly string $category = 'default',
        public readonly array $tags = [],
        public readonly bool $enabled = true,
        public readonly string $missed = 'coalesce',
        public readonly bool $withoutOverlapping = false,
        public readonly array $dependencies = [],
    ) {
        foreach ([$id, $job, $category, $queue] as $name) {
            QueueConfig::queueName($name);
        }

        if (
            $version < 1
            || $version > 65535
            || $jobVersion < 1
            || $jobVersion > 65535
            || $priority < -32768
            || $priority > 32767
            || !in_array($missed, ['skip', 'coalesce', 'catchUp'], true)
            || count($tags) > 32
        ) {
            throw new InvalidArgumentException('Invalid task version, priority, tags, or missed policy.');
        }

        foreach ($tags as $tag) {
            QueueConfig::queueName($tag);
        }

        if (count($dependencies) > 32 || count(array_unique($dependencies, SORT_REGULAR)) !== count($dependencies)) {
            throw new InvalidArgumentException('Dependencies require a unique list of up to 32 tasks.');
        }
        foreach ($dependencies as $dependency) {
            if ($dependency === $id) {
                throw new InvalidArgumentException('Task cannot depend on itself.');
            }
            QueueConfig::queueName($dependency);
        }

        $this->payload = Payload::copy($payload, 65536);
    }

    public function occurrenceId(string $scope, DateTimeImmutable $at): string {
        return hash('sha256', json_encode([$scope, $this->id, $this->version, $at->getTimestamp()], JSON_THROW_ON_ERROR));
    }
}
