<?php

declare(strict_types=1);

use Mammu\Enum\DbDriver;
use Mammu\Enum\HttpBodyEncoded;
use Mammu\Enum\HttpMethod;
use Mammu\Enum\HttpStatusCode;
use Mammu\Enum\Protocol;

it('preserves backed integer values for all ported enums', function (): void {
    expect(DbDriver::MySQL->value)->toBe(1)
        ->and(DbDriver::SQLServer->value)->toBe(2)
        ->and(DbDriver::PostgreSQL->value)->toBe(3)
        ->and(DbDriver::SQLite->value)->toBe(4)
        ->and(HttpBodyEncoded::JSON->value)->toBe(1)
        ->and(HttpBodyEncoded::URLEncoded->value)->toBe(2)
        ->and(HttpBodyEncoded::Multipart->value)->toBe(3)
        ->and(HttpMethod::GET->value)->toBe(1)
        ->and(HttpMethod::POST->value)->toBe(2)
        ->and(HttpMethod::PUT->value)->toBe(3)
        ->and(HttpMethod::DELETE->value)->toBe(4)
        ->and(HttpStatusCode::OK->value)->toBe(200)
        ->and(HttpStatusCode::NO_CONTENT->value)->toBe(204)
        ->and(HttpStatusCode::UNAUTHORIZED->value)->toBe(401)
        ->and(HttpStatusCode::INTERNAL_SERVER_ERROR->value)->toBe(500)
        ->and(Protocol::Http->value)->toBe(1)
        ->and(Protocol::Https->value)->toBe(2)
        ->and(Protocol::Smtp->value)->toBe(11);
});
