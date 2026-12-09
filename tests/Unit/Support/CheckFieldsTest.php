<?php

declare(strict_types=1);

use Mammu\Http\HttpResponseException;
use Mammu\Support\CheckFields;

it('accepts valid field definitions', function (): void {
    $result = CheckFields::check([
        'name' => ['content' => 'Alice'],
        'email' => ['content' => 'alice@example.com', 'specialCheck' => 'email'],
        'document' => ['content' => '529.982.247-25', 'specialCheck' => 'cpf'],
        'active' => ['content' => true, 'isBoolean' => true],
        'role' => ['content' => 'ADMIN', 'accept' => ['admin', 'user'], 'caseSensitive' => false],
        'tags' => ['content' => ['php', 'sql'], 'specialCheck' => 'isArray'],
        'address' => ['content' => ['street' => 'Main'], 'specialCheck' => 'array', 'fields' => ['street']],
    ]);

    expect($result)->toBeTrue();
});

it('raises a controlled 400 response for invalid fields', function (): void {
    $invalid = [
        'email' => ['content' => 'invalid', 'specialCheck' => 'email'],
        'active' => ['content' => 'yes', 'isBoolean' => true],
        'missing' => ['content' => ''],
        'role' => ['content' => 'guest', 'accept' => ['admin', 'user']],
    ];

    expect(static fn (): bool => CheckFields::check($invalid))->toThrow(HttpResponseException::class);

    try {
        CheckFields::check($invalid);
    } catch (HttpResponseException $exception) {
        $payload = $exception->getPayload();

        expect($exception->getStatus())->toBe(400)
            ->and($payload['message'])->toBe('Error validating protected items in request')
            ->and($payload['data'])->toHaveCount(4)
            ->and($payload['data'][0]['field'])->toBe('email')
            ->and($payload['data'][3]['field'])->toBe('role');
    }
});

it('validates required fields declared in router docs', function (): void {
    $fields = [
        ['name' => 'email', 'required' => true, 'location' => 'body', 'specialCheck' => 'email'],
        ['name' => 'id', 'required' => true, 'location' => 'urlcomponent'],
        ['name' => 'optional', 'required' => false, 'location' => 'body'],
    ];

    expect(static function () use ($fields): void {
        CheckFields::checkFromDocsFields($fields, ['email' => 'user@example.com']);
    })->not->toThrow(HttpResponseException::class);

    expect(static function () use ($fields): void {
        CheckFields::checkFromDocsFields($fields, []);
    })->toThrow(HttpResponseException::class);
});
