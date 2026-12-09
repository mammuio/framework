<?php

declare(strict_types=1);

namespace Mammu\Enum;

enum DbDriver: int {
    case MySQL = 1;
    case SQLServer = 2;
    case PostgreSQL = 3;
    case SQLite = 4;
}
