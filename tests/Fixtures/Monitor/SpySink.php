<?php

declare(strict_types=1);

namespace Tests\Fixtures\Monitor;

use Mammu\Monitor\Sinks\SinkInterface;
use Throwable;

final class SpySink implements SinkInterface {
    /** @var list<array<string, list<array<string, mixed>>>> */
    public array $batches = [];

    public int $calls = 0;

    public function __construct(
        private readonly ?Throwable $throw = null,
    ) {
    }

    public function write(array $batch): void {
        $this->calls++;

        if ($this->throw !== null) {
            throw $this->throw;
        }

        $this->batches[] = $batch;
    }
}
