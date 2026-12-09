<?php

declare(strict_types=1);

use Mammu\Support\Uuid;

it('generates time-ordered UUID v7 by default and preserves v4 compatibility', function (): void {
    $first = Uuid::generate();
    usleep(2000);
    $second = Uuid::v7();
    $v4 = Uuid::v4();

    expect(Uuid::isV7($first))->toBeTrue()
        ->and(Uuid::isV7($second))->toBeTrue()
        ->and(Uuid::isValid($first))->toBeTrue()
        ->and(strcmp($first, $second) < 0)->toBeTrue()
        ->and(Uuid::isV4($v4))->toBeTrue()
        ->and(Uuid::isV4(Uuid::generate(4)))->toBeTrue()
        ->and(Uuid::isValid($v4))->toBeTrue()
        ->and(Uuid::isValid('not-a-uuid'))->toBeFalse();
});
