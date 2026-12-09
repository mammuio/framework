<?php

declare(strict_types=1);

namespace Mammu\Monitor\Sinks;

/**
 * Destination for monitor batches.
 */
interface SinkInterface {
    /**
     * Writes a batch of monitor rows.
     *
     * @param array<string, list<array<string, mixed>>> $batch
     */
    public function write(array $batch): void;
}
