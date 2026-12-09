<?php

declare(strict_types=1);

use Mammu\Database\Create;
use Mammu\Database\Read;
use Mammu\Http\ControllerBase;

it('exposes case-insensitive HTTP method helpers', function (): void {
    $previousServer = $_SERVER;
    $previousGet = $_GET;

    try {
        $_GET = [];

        foreach (['GET' => 'isGet', 'POST' => 'isPost', 'PUT' => 'isPut', 'DELETE' => 'isDelete'] as $method => $helper) {
            $_SERVER['REQUEST_METHOD'] = strtolower($method);
            $controller = new ControllerBase();

            expect($controller->{$helper}())->toBeTrue();

            foreach (['isGet', 'isPost', 'isPut', 'isDelete'] as $other) {
                if ($other !== $helper) {
                    expect($controller->{$other}())->toBeFalse();
                }
            }
        }
    } finally {
        $_SERVER = $previousServer;
        $_GET = $previousGet;
    }
});

it('commits and rolls back transactions through runServiceTransaction', function (): void {
    $connections = createTestConnections([
        'CREATE TABLE users (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL)',
    ]);
    $controller = new ControllerBase($connections);
    $create = new Create($connections);
    $read = new Read($connections);

    $result = $controller->runServiceTransaction(
        fn (): array => [$create->insert('users', ['name' => 'kept']), null, 201],
    );

    expect($result[2])->toBe(201)
        ->and($read->select('users'))->toHaveCount(1);

    $controller->runServiceTransaction(
        static fn (): array => ['rejected', null, 422],
    );

    expect($read->select('users'))->toHaveCount(1)
        ->and($connections->inTransaction())->toBeFalse();
});

it('rolls back a service transaction when the callback throws', function (): void {
    $connections = createTestConnections([
        'CREATE TABLE users (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL)',
    ]);
    $controller = new ControllerBase($connections);
    $create = new Create($connections);
    $read = new Read($connections);

    $action = static function () use ($create): void {
        $create->insert('users', ['name' => 'rolled back']);
        throw new RuntimeException('boom');
    };

    expect(fn () => $controller->runServiceTransaction($action))
        ->toThrow(RuntimeException::class, 'boom')
        ->and($read->select('users'))->toHaveCount(0)
        ->and($connections->inTransaction())->toBeFalse();
});

it('requires an explicit ConnectionManager for transactions', function (): void {
    $controller = new ControllerBase(null);

    expect(fn () => $controller->initTransaction())->toThrow(RuntimeException::class)
        ->and(fn () => $controller->commitTransaction())->toThrow(RuntimeException::class)
        ->and(fn () => $controller->rollBackTransaction())->toThrow(RuntimeException::class);
});
