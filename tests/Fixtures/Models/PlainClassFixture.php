<?php

declare(strict_types=1);

namespace Tests\Fixtures\Models;

/**
 * A class that exists but is not a mapped model (no #[Table] attribute).
 */
class PlainClassFixture {
    public int $id = 1;
}
