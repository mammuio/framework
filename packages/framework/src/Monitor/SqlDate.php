<?php

declare(strict_types=1);

namespace Mammu\Monitor;

use Mammu\Database\Dialect\DialectInterface;
use Mammu\Database\Dialect\SqlServerDialect;

/**
 * Datetime format for values **bound** to datetime columns.
 *
 * SQL Server reads `'Y-m-d H:i:s'` according to the session language (under
 * `Portuguese`, day and month swap); the ISO 8601 form `Y-m-d\TH:i:s` is read
 * the same way in any language. Only SQL Server receives the `T`: in SQLite
 * the comparison is textual and `'...T10:00:00' > '... 10:00:00'` would break
 * rows stored with a space. Everything stored/compared in PHP stays
 * `Y-m-d H:i:s`.
 */
final class SqlDate {
    /**
     * `Y-m-d H:i:s` → dialect form; input in another format is returned unchanged.
     */
    public static function bind(string $ymdHis, DialectInterface $dialect): string {
        if (!$dialect instanceof SqlServerDialect
            || preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D', $ymdHis) !== 1) {
            return $ymdHis;
        }
        return substr($ymdHis, 0, 10) . 'T' . substr($ymdHis, 11);
    }
}
