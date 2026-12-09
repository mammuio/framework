<?php

declare(strict_types=1);

namespace Mammu\Model\Attributes;

use Attribute;

#[Attribute(Attribute::TARGET_PROPERTY)]
class Nullable {
    public function __construct(
        public bool $nullable = true,
    ) {
    }
}
