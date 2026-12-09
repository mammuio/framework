<?php

declare(strict_types=1);

use Mammu\Http\Http;
use Mammu\Http\HttpResponseException;
use Mammu\Http\Response;

it('builds JSON responses and rejects invalid HTTP status codes', function (): void {
    $response = Response::json(['ok' => true], 201, ['X-Custom' => 'abc']);

    expect($response->status)->toBe(201)
        ->and($response->body)->toBe('{"ok":true}')
        ->and($response->headers['Content-Type'])->toBe('application/json')
        ->and($response->headers['X-Custom'])->toBe('abc');

    expect(static fn (): Response => new Response('', 999))
        ->toThrow(InvalidArgumentException::class);
});

it('throws HttpResponseException from Http helpers instead of calling exit', function (): void {
    expect(static fn (): never => Http::response('Created', ['id' => 10], 201))
        ->toThrow(HttpResponseException::class);

    try {
        Http::response('Created', ['id' => 10], 201);
    } catch (HttpResponseException $e) {
        expect($e->getStatus())->toBe(201)
            ->and($e->getPayload())->toBe(['message' => 'Created', 'data' => ['id' => 10]])
            ->and($e->getResponse()->body)->toBe('{"message":"Created","data":{"id":10}}');
    }
});
