<?php

declare(strict_types=1);

use Mammu\Monitor\MissingTable;
use PDOException;
use RuntimeException;

it('recognizes missing table errors from every supported driver', function (string $message): void {
    $exception = new PDOException($message);

    expect(MissingTable::matches($exception))->toBeTrue()
        ->and(MissingTable::suffix($exception))->toBe(' ' . MissingTable::HINT);
})->with([
    'sqlite' => ['SQLSTATE[HY000]: General error: 1 no such table: mammu_monitor_requests'],
    'mysql' => ["Table 'app.mammu_monitor_requests' doesn't exist"],
    'postgresql text' => ['relation "mammu_monitor_requests" does not exist'],
    'postgresql code' => ['SQLSTATE[42P01]: Undefined table: 7 ERROR: relation does not exist'],
    'sql server' => ["Invalid object name 'mammu_monitor_requests'."],
    'mysql view' => ['Base table or view not found: 1146'],
    'mysql code' => ['SQLSTATE[42S02]: Base table or view not found'],
]);

it('ignores unrelated failures', function (): void {
    $exception = new RuntimeException('connection refused');

    expect(MissingTable::matches($exception))->toBeFalse()
        ->and(MissingTable::suffix($exception))->toBe('');
});
