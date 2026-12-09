<?php

declare(strict_types=1);

namespace Mammu\Enum;

enum Protocol: int {
    case Http = 1;
    case Https = 2;
    case Smtp = 11;
}
