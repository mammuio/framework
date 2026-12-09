<?php

declare(strict_types=1);

namespace Mammu\Queue;

use InvalidArgumentException;

/**
 * Allow-list of job name/version pairs. No discovery, reflection, or object deserialization.
 */
final class Registry {
    /** @var array<string, Job> */
    private array $jobs = [];

    public function register(Job $job): void {
        $key = $job->name . ':' . $job->version;
        if (isset($this->jobs[$key])) {
            throw new InvalidArgumentException('Job and version already registered: ' . $key);
        }
        $this->jobs[$key] = $job;
    }

    public function get(string $name, int $version): Job {
        return $this->jobs[$name . ':' . $version]
            ?? throw new InvalidArgumentException('Job name/version not registered.');
    }
}
