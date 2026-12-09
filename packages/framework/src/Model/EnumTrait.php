<?php

declare(strict_types=1);

namespace Mammu\Model;

trait EnumTrait {
    public static function verifyCaseExistByKey(mixed $key): mixed {
        $found = array_filter(self::cases(), static fn (mixed $item): bool => $item->value == $key);

        return $found === [] ? false : current($found);
    }

    public static function verifyCaseExistByName(string $name): mixed {
        $found = array_filter(self::cases(), static fn (mixed $item): bool => $item->name == $name);

        return $found === [] ? false : current($found);
    }

    public static function verifyCaseExistByMethod(string $method, mixed $response): mixed {
        $found = array_filter(self::cases(), static fn (mixed $item): bool => $item->{$method}() == $response);

        return $found === [] ? false : current($found);
    }

    /**
     * @return list<mixed>
     */
    public static function getListByMethod(string $method): array {
        $items = [];
        foreach (self::cases() as $item) {
            $items[] = $item->{$method}();
        }

        return $items;
    }
}
