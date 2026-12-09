<?php

declare(strict_types=1);

namespace Mammu\Cache;

use LogicException;
use Symfony\Component\Cache\Adapter\PdoAdapter;

/**
 * Prevents adapter DDL fallback; schema must be installed via Installer/Phinx.
 */
final class DatabaseAdapter extends PdoAdapter {
    public function createTable(): void {
        throw new LogicException('Install Cache explicitly via module:install cache.');
    }
}
