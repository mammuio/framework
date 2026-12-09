<?php

declare(strict_types=1);

namespace Mammu\Model\Attributes;

use Attribute;

#[Attribute(Attribute::TARGET_CLASS)]
class Database {
    public function __construct(
        public string $name = 'default',
    ) {
    }
}
