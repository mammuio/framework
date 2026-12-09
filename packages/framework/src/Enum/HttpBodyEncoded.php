<?php

declare(strict_types=1);

namespace Mammu\Enum;

enum HttpBodyEncoded: int {
    case JSON = 1;
    case URLEncoded = 2;
    case Multipart = 3;
}
