<?php

declare(strict_types=1);

namespace Mammu\Model;

/**
 * Carries the result of a Model::create() operation.
 *
 * Provides structured access to whether the insert succeeded and
 * the identity value assigned by the database (when the primary
 * key is auto-generated).
 */
final class CreateResult {
    public function __construct(
        public readonly bool $success,
        /** @var int|string|null */
        public readonly mixed $identity = null,
    ) {
    }

    public function __toString(): string {
        return $this->success
            ? sprintf('CreateResult(success: true, identity: %s)', $this->identity ?? 'null')
            : 'CreateResult(success: false)';
    }
}
