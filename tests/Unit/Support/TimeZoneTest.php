<?php

declare(strict_types=1);

use Mammu\Support\TimeZone;

it('lists time zones with offsets sorted by identifier', function (): void {
    expect(TimeZone::getAllTimeZones(DateTimeZone::UTC))->toBe([
        ['identifier' => 'UTC', 'offset' => 0],
    ]);
});

it('renders time zones for select inputs', function (): void {
    expect(TimeZone::getListForSelect(DateTimeZone::UTC))->toBe([
        'UTC (GMT+0)',
    ]);
});
