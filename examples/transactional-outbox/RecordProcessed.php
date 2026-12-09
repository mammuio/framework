<?php

declare(strict_types=1);

namespace Mammu\Examples\TransactionalOutbox;

final readonly class RecordProcessed {
    public function __construct(public int $recordId) {
    }
}
