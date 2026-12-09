<?php

declare(strict_types=1);

namespace Mammu\Runtime;

/**
 * Application service holding temporary state scoped to a single execution or request.
 */
interface ResettableInterface {
    public function reset(): void;
}
