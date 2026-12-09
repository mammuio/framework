<?php

declare(strict_types=1);

use Mammu\Http\RequestResult;
use Mammu\Support\Ip;
use Tests\Fixtures\Http\FakeHttpTransport;

it('detects the client IP from proxy headers and the remote address', function (): void {
    $previous = $_SERVER;

    try {
        $_SERVER['HTTP_CLIENT_IP'] = 'invalid';
        $_SERVER['HTTP_X_FORWARDED_FOR'] = '203.0.113.7, 10.0.0.1';
        $_SERVER['REMOTE_ADDR'] = '198.51.100.9';
        expect(Ip::getIp())->toBe('203.0.113.7');

        unset($_SERVER['HTTP_X_FORWARDED_FOR']);
        expect(Ip::getIp())->toBe('198.51.100.9');

        unset($_SERVER['HTTP_CLIENT_IP'], $_SERVER['REMOTE_ADDR']);
        expect(Ip::getIp())->toBeNull();
    } finally {
        $_SERVER = $previous;
    }
});

it('geolocates an explicit IP through the injected transport', function (): void {
    $transport = new FakeHttpTransport(
        static fn (): RequestResult => new RequestResult(200, 'application/json', 0.05, json_encode([
            'success' => true,
            'ip' => '8.8.8.8',
            'city' => 'Mountain View',
            'region' => 'California',
            'region_code' => 'CA',
            'country' => 'United States',
            'country_code' => 'US',
            'latitude' => 37.4,
            'longitude' => -122.1,
            'timezone' => ['id' => 'America/Los_Angeles'],
        ], JSON_THROW_ON_ERROR)),
    );

    $info = Ip::getInfo('8.8.8.8', $transport);

    expect($transport->calls[0]['url'])->toBe('https://ipwho.is/8.8.8.8')
        ->and($info)->toBe([
            'framework' => false,
            'ip' => ['send' => '8.8.8.8', 'apiFind' => '8.8.8.8', 'changed' => false],
            'geolocation' => [
                'city' => 'Mountain View',
                'region' => ['name' => 'California', 'code' => 'CA'],
                'country' => ['name' => 'United States', 'code' => 'US'],
                'coordenates' => ['lat' => 37.4, 'lng' => -122.1],
            ],
            'timezone' => 'America/Los_Angeles',
        ]);
});

it('replaces loopback addresses and auto-detects the client IP', function (): void {
    $previous = $_SERVER;
    $transport = new FakeHttpTransport(
        static fn (): RequestResult => new RequestResult(200, 'application/json', 0.05, '{"success":true,"ip":"8.8.8.8"}'),
    );

    try {
        $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
        $info = Ip::getInfo(null, $transport);

        expect($transport->calls[0]['url'])->toBe('https://ipwho.is/8.8.8.8')
            ->and($info['framework'])->toBeTrue()
            ->and($info['ip']['changed'])->toBeFalse();
    } finally {
        $_SERVER = $previous;
    }
});

it('returns a documented fallback when geolocation fails', function (): void {
    $unsuccessful = new FakeHttpTransport(
        static fn (): RequestResult => new RequestResult(200, 'application/json', 0.01, '{"success":false}'),
    );
    $failing = new FakeHttpTransport(
        static fn (): RequestResult => throw new RuntimeException('offline'),
    );

    $invalid = Ip::getInfo('not-an-ip', $unsuccessful);
    $failed = Ip::getInfo('8.8.8.8', $unsuccessful);
    $offline = Ip::getInfo('8.8.8.8', $failing);

    expect($invalid)->toBe(['framework' => false, 'ip' => ['send' => 'not-an-ip']])
        ->and($failed)->toBe(['framework' => false, 'ip' => ['send' => '8.8.8.8']])
        ->and($offline)->toBe(['framework' => false, 'ip' => ['send' => '8.8.8.8']])
        ->and($unsuccessful->calls)->toHaveCount(1);
});
