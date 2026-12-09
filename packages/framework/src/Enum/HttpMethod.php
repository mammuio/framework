<?php

declare(strict_types=1);

namespace Mammu\Enum;

enum HttpMethod: int {
    case GET = 1;
    case POST = 2;
    case PUT = 3;
    case DELETE = 4;
}
