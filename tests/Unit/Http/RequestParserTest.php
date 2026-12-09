<?php

declare(strict_types=1);

use Mammu\Http\RequestParser;

it('parses JSON bodies and lets body fields take precedence over query parameters', function (): void {
    $prevServer = $_SERVER;
    $prevGet = $_GET;

    $_SERVER['CONTENT_TYPE'] = 'application/json; charset=utf-8';
    $_GET = ['_url' => 'users', 'page' => '2', 'name' => 'from_query'];

    try {
        $parsed = RequestParser::parseBody('{"name":"from_body","active":true}');
        expect($parsed)->toBe([
            'page' => '2',
            'name' => 'from_body',
            'active' => true,
        ]);
    } finally {
        $_SERVER = $prevServer;
        $_GET = $prevGet;
    }
});

it('extracts bearer tokens case-insensitively from headers', function (): void {
    expect(RequestParser::extractBearerToken(['Authorization' => 'Bearer tok_123']))->toBe('tok_123')
        ->and(RequestParser::extractBearerToken(['authorization' => 'bearer tok_456']))->toBe('tok_456')
        ->and(RequestParser::extractBearerToken(['authorization' => 'Basic abc']))->toBeNull();
});
