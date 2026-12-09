<?php

declare(strict_types=1);

namespace Mammu\Model\Attributes;

use Attribute;

#[Attribute(Attribute::TARGET_PROPERTY)]
class Standard {
    public function __construct(
        public mixed $value = null,
    ) {
    }
}
