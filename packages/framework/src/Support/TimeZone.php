<?php

declare(strict_types=1);

namespace Mammu\Support;

use DateTime;
use DateTimeZone;

/**
 * Time zone listing helpers for forms and selects.
 */
final class TimeZone {
    /**
     * @return list<array{identifier: string, offset: int|float}>
     */
    public static function getAllTimeZones(int $filter = DateTimeZone::ALL): array {
        $identifiers = DateTimeZone::listIdentifiers($filter);
        $timeZones = [];

        foreach ($identifiers as $identifier) {
            $timeZone = new DateTimeZone($identifier);
            $timeZones[] = [
                'identifier' => $identifier,
                'offset' => $timeZone->getOffset(new DateTime()) / 3600,
            ];
        }

        usort(
            $timeZones,
            static fn (array $left, array $right): int => strcmp($left['identifier'], $right['identifier']),
        );

        return $timeZones;
    }

    /**
     * @return list<string>
     */
    public static function getListForSelect(int $filter = DateTimeZone::ALL): array {
        $items = [];

        foreach (self::getAllTimeZones($filter) as $zone) {
            $items[] = $zone['identifier'] . ' (GMT' . ($zone['offset'] >= 0 ? '+' : '') . $zone['offset'] . ')';
        }

        return $items;
    }
}
