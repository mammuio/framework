<?php

declare(strict_types=1);

namespace Mammu\Cache;

use LogicException;
use Symfony\Component\Lock\Store\PdoStore;

/**
 * Prevents lock store DDL fallback; schema must be installed via Installer/Phinx.
 */
final class DatabaseLockStore extends PdoStore {
    public function createTable(): void {
        throw new LogicException('Install Cache explicitly via module:install cache.');
    }
}
