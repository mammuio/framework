<?php

declare(strict_types=1);

namespace Mammu\Model\Attributes;

use Attribute;

#[Attribute(Attribute::TARGET_PROPERTY)]
class Enum {
    public function __construct(
        public string $enumClass,
    ) {
    }
}
