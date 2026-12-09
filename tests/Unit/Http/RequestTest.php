<?php

declare(strict_types=1);

use Mammu\Enum\HttpBodyEncoded;
use Mammu\Http\Request;
use Mammu\Http\RequestResult;
use Tests\Fixtures\Http\FakeHttpTransport;

it('builds JSON requests and decodes JSON responses', function (): void {
    $requestTransport = new FakeHttpTransport();

    $result = (new Request($requestTransport))
        ->method('post')
        ->url('https://api.test/users')
        ->headers(['X-Trace' => 'abc'])
        ->body(['name' => 'Alice'])
        ->send();

    expect($result)->toBeInstanceOf(RequestResult::class)
        ->and($result->code)->toBe(200)
        ->and($result->body)->toBe(['ok' => true])
        ->and($result->successful())->toBeTrue();

    $call = $requestTransport->calls[0];
    expect($call['method'])->toBe('POST')
        ->and($call['url'])->toBe('https://api.test/users')
        ->and($call['body'])->toBe('{"name":"Alice"}')
        ->and($call['headers'])->toMatchArray([
            'X-Trace' => 'abc',
            'Content-Type' => 'application/json',
        ]);
});

it('appends URL-encoded bodies to the query string', function (): void {
    $transport = new FakeHttpTransport();

    (new Request($transport))
        ->method('GET')
        ->url('https://api.test/users?active=1')
        ->body(['page' => 2, 'search' => 'a b'], HttpBodyEncoded::URLEncoded)
        ->send();

    expect($transport->calls[0]['url'])
        ->toBe('https://api.test/users?active=1&page=2&search=a+b')
        ->and($transport->calls[0]['body'])->toBeNull()
        ->and($transport->calls[0]['headers'])->toBe([]);
});

it('passes multipart arrays through without forcing a content type', function (): void {
    $transport = new FakeHttpTransport();

    (new Request($transport))
        ->method('POST')
        ->url('https://api.test/upload')
        ->body(['file' => 'contents', 'name' => 'a'], HttpBodyEncoded::Multipart)
        ->send();

    expect($transport->calls[0]['body'])->toBe(['file' => 'contents', 'name' => 'a'])
        ->and($transport->calls[0]['headers'])->toBe([]);
});

it('supports raw bodies with an explicit content type', function (): void {
    $transport = new FakeHttpTransport();

    (new Request($transport))
        ->method('PUT')
        ->url('https://api.test/raw')
        ->rawBody('<root/>', 'application/xml')
        ->send();

    expect($transport->calls[0]['body'])->toBe('<root/>')
        ->and($transport->calls[0]['headers'])->toBe(['Content-Type' => 'application/xml']);
});

it('wraps the transport call with an optional tracker', function (): void {
    $tracked = [];
    $transport = new FakeHttpTransport(
        static fn (): RequestResult => new RequestResult(201, 'text/plain', 0.02, 'created'),
    );

    $result = (new Request($transport, function (string $method, string $url, callable $execute) use (&$tracked): RequestResult {
        $tracked[] = $method . ' ' . $url;
        $value = $execute();
        $tracked[] = (string) $value->code;

        return $value;
    }))
        ->method('POST')
        ->url('https://api.test/tracked')
        ->send();

    expect($result->code)->toBe(201)
        ->and($result->body)->toBe('created')
        ->and($tracked)->toBe(['POST https://api.test/tracked', '201']);
});

it('keeps non-JSON responses untouched', function (): void {
    $transport = new FakeHttpTransport(
        static fn (): RequestResult => new RequestResult(200, 'text/html', 0.01, '<h1>ok</h1>'),
    );

    $result = (new Request($transport))->method('GET')->url('https://api.test/html')->send();

    expect($result->body)->toBe('<h1>ok</h1>');
});

it('keeps a JSON response as a string when it cannot be decoded', function (): void {
    $transport = new FakeHttpTransport(
        static fn (): RequestResult => new RequestResult(200, 'application/json; charset=utf-8', 0.01, '{invalid'),
    );

    $result = (new Request($transport))->method('GET')->url('https://api.test/broken')->send();

    expect($result->body)->toBe('{invalid');
});

it('validates methods, URLs and timeouts', function (): void {
    $request = new Request(new FakeHttpTransport());

    expect(fn () => $request->method('bad method'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $request->url('  '))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $request->timeout(-1))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $request->timeout(10, -1))->toThrow(InvalidArgumentException::class);
});

it('requires a method and URL before sending', function (): void {
    $transport = new FakeHttpTransport();

    expect(fn () => (new Request($transport))->url('https://api.test')->send())
        ->toThrow(LogicException::class, 'HTTP method is not set.');

    expect(fn () => (new Request($transport))->method('GET')->send())
        ->toThrow(LogicException::class, 'Request URL is not set.');
});

it('propagates transport failures without swallowing them', function (): void {
    $transport = new FakeHttpTransport(
        static fn (): RequestResult => throw new RuntimeException('connection refused'),
    );

    expect(fn () => (new Request($transport))->method('GET')->url('https://api.test')->send())
        ->toThrow(RuntimeException::class, 'connection refused');
});
