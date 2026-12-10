<?php

declare(strict_types=1);

use Mammu\Http\HttpTransportInterface;
use Mammu\Http\RequestResult;
use Mammu\Realtime\BroadcastRealtimeTransport;
use Mammu\Realtime\CachePresenceStore;
use Mammu\Realtime\ChannelAuthorizer;
use Mammu\Realtime\ChannelPolicyInterface;
use Mammu\Realtime\InMemoryPresenceStore;
use Mammu\Realtime\InMemoryRealtimeTransport;
use Mammu\Realtime\MercureRealtimeTransport;
use Mammu\Realtime\NullRealtimeTransport;
use Mammu\Realtime\PresenceService;
use Mammu\Realtime\PublishResult;
use Mammu\Realtime\PusherRealtimeTransport;
use Mammu\Realtime\RealtimeCapabilities;
use Mammu\Realtime\RealtimeException;
use Mammu\Realtime\RealtimeJwtService;
use Mammu\Realtime\RealtimeManager;
use Mammu\Realtime\RealtimeMessage;
use Mammu\Realtime\RealtimeTransportInterface;
use Mammu\Realtime\SubscriberTokenIssuer;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Psr16Cache;

it('returns non-accepted result for NullRealtimeTransport', function (): void {
    $transport = new NullRealtimeTransport();
    $manager = new RealtimeManager($transport);

    $result = $manager->publish(new RealtimeMessage(['public.news'], 'created', ['id' => 1]));

    expect($result->accepted)->toBeFalse()
        ->and($result->driver)->toBe('null')
        ->and($result->transportMode)->toBe('null');
});

it('publishes and resets state in InMemoryRealtimeTransport', function (): void {
    $transport = new InMemoryRealtimeTransport();
    $manager = new RealtimeManager($transport);

    $result = $manager->publish(new RealtimeMessage(['tenant.1.orders', 'user.9'], 'order.paid', ['total' => 50], private: true));

    expect($result->accepted)->toBeTrue()
        ->and($result->driver)->toBe('in_memory')
        ->and($transport->published())->toHaveCount(1);

    $transport->reset();
    expect($transport->published())->toHaveCount(0);
});

it('publishes to Mercure over authenticated HTTP transport', function (): void {
    $captured = [];
    $http = new class ($captured) implements HttpTransportInterface {
        /** @param array<int, array<string, mixed>> $captured */
        public function __construct(private array &$captured) {
        }

        public function send(string $method, string $url, array|string|null $body, array $headers, int $timeout, int $connectTimeout): RequestResult {
            $this->captured[] = compact('method', 'url', 'body', 'headers');

            return new RequestResult(code: 200, contentType: 'text/plain', timing: 1.0, body: 'urn:uuid:123');
        }
    };

    $transport = new MercureRealtimeTransport('https://hub.example/.well-known/mercure', 'jwt-token', $http, allowNativePublish: false);
    $result = $transport->publish(new RealtimeMessage(['tenant.1.chat'], 'message.sent', ['text' => 'hi'], id: 'msg-1', private: true));

    expect($result->accepted)->toBeTrue()
        ->and($result->transportMode)->toBe('http')
        ->and($captured)->toHaveCount(1)
        ->and($captured[0]['headers']['Authorization'])->toBe('Bearer jwt-token')
        ->and((string) $captured[0]['body'])->toContain('private=on');

    parse_str((string) $captured[0]['body'], $form);
    expect(json_decode($form['data'], true))->toBe([
        'event' => 'message.sent',
        'channel' => 'tenant.1.chat',
        'topics' => ['tenant.1.chat'],
        'data' => ['text' => 'hi'],
    ]);
});

it('throws RealtimeException when Mercure hub returns error status', function (): void {
    $http = new class () implements HttpTransportInterface {
        public function send(string $method, string $url, array|string|null $body, array $headers, int $timeout, int $connectTimeout): RequestResult {
            return new RequestResult(code: 503, contentType: 'text/plain', timing: 1.0, body: 'unavailable');
        }
    };

    $transport = new MercureRealtimeTransport('https://hub.example/.well-known/mercure', 'jwt-token', $http, allowNativePublish: false);

    expect(fn () => $transport->publish(new RealtimeMessage(['a'], 'ev')))
        ->toThrow(RealtimeException::class, 'HTTP 503');
});

it('publishes to Pusher-compatible hub with HMAC signature', function (): void {
    $captured = [];
    $http = new class ($captured) implements HttpTransportInterface {
        /** @param array<int, array<string, mixed>> $captured */
        public function __construct(private array &$captured) {
        }

        public function send(string $method, string $url, array|string|null $body, array $headers, int $timeout, int $connectTimeout): RequestResult {
            $this->captured[] = compact('method', 'url', 'body', 'headers');

            return new RequestResult(code: 200, contentType: 'application/json', timing: 1.0, body: '{}');
        }
    };

    $transport = new PusherRealtimeTransport('app-1', 'key-1', 'secret-1', 'https://soketi.example', $http);
    $result = $transport->publish(new RealtimeMessage(['private-room'], 'ping', ['ok' => true]));

    expect($result->accepted)->toBeTrue()
        ->and($result->driver)->toBe('pusher')
        ->and($captured[0]['url'])->toContain('/apps/app-1/events?')
        ->and($captured[0]['url'])->toContain('auth_signature=');
});

it('separates subscriber and publisher claims in RealtimeJwtService', function (): void {
    $jwt = new RealtimeJwtService('super-secret-key');
    $subToken = $jwt->createSubscriberToken(['tenant.1.chat']);
    $pubToken = $jwt->createPublisherToken(['tenant.1.chat']);

    $subPayload = json_decode((string) base64_decode(strtr(explode('.', $subToken)[1], '-_', '+/')), true);
    $pubPayload = json_decode((string) base64_decode(strtr(explode('.', $pubToken)[1], '-_', '+/')), true);

    expect($subPayload['mercure'])->toBe(['subscribe' => ['tenant.1.chat']])
        ->and($pubPayload['mercure'])->toBe(['publish' => ['tenant.1.chat']]);

    $pusherAuth = $jwt->createPusherChannelAuth('app-key', '123.456', 'private-chat');
    expect($pusherAuth)->toStartWith('app-key:');
});

it('enforces tenant and user boundaries in ChannelAuthorizer', function (): void {
    $auth = new ChannelAuthorizer();

    expect($auth->authorizeSubscribe('tenant.10.orders', '10', 'u1'))->toBeTrue()
        ->and($auth->authorizeSubscribe('tenant.20.orders', '10', 'u1'))->toBeFalse()
        ->and($auth->authorizeSubscribe('user.u1.inbox', '10', 'u1'))->toBeTrue()
        ->and($auth->authorizePublish('tenant.10.orders', '10', null))->toBeFalse();
});

it('tracks multi-device presence and TTL expiration independently', function (): void {
    $store = new InMemoryPresenceStore();
    $presence = new PresenceService($store, defaultTtlSeconds: 60);

    $presence->heartbeat('room.1', 'user-1', 'ios', now: 1000);
    $presence->heartbeat('room.1', 'user-1', 'web', now: 1000);

    expect($presence->isUserOnline('room.1', 'user-1', now: 1010))->toBeTrue()
        ->and($presence->deviceCount('room.1', 'user-1', now: 1010))->toBe(2);

    // Disconnecting one device keeps user online
    $presence->leave('room.1', 'user-1', 'ios');
    expect($presence->isUserOnline('room.1', 'user-1', now: 1010))->toBeTrue()
        ->and($presence->deviceCount('room.1', 'user-1', now: 1010))->toBe(1);

    // After TTL expiration, user is offline
    expect($presence->isUserOnline('room.1', 'user-1', now: 1061))->toBeFalse();
});

it('persists presence in CachePresenceStore over PSR-16', function (): void {
    $cache = new Psr16Cache(new ArrayAdapter());
    $store = new CachePresenceStore($cache);
    $presence = new PresenceService($store, defaultTtlSeconds: 30);

    $presence->heartbeat('room.2', 'user-2', 'android', now: 2000);

    expect($presence->onlineUsers('room.2', now: 2010))->toBe(['user-2'])
        ->and($presence->onlineUsers('room.2', now: 2031))->toBe([]);
});

it('adds the issuer claim to Mercure JWTs only when configured', function (): void {
    $claims = static fn (string $jwt): array => json_decode(base64_decode(strtr(explode('.', $jwt)[1], '-_', '+/')), true);

    expect($claims((new RealtimeJwtService('s'))->createSubscriberToken(['a'])))->not->toHaveKey('iss')
        ->and($claims((new RealtimeJwtService('s', 60, 'https://hub'))->createSubscriberToken(['a']))['iss'])->toBe('https://hub');
});

it('issues subscriber tokens only for channels the policy allows', function (): void {
    $policy = new class () implements ChannelPolicyInterface {
        public function allows(string $channel): bool {
            return $channel === 'general' || $channel === 'private-user-ana';
        }
    };
    $issued = (new SubscriberTokenIssuer(new RealtimeJwtService('s'), 600))
        ->issue(['general', 'private-user-ana', 'private-user-bia', 'bad channel', 42], $policy);
    $claims = json_decode(base64_decode(strtr(explode('.', $issued['token'])[1], '-_', '+/')), true);

    expect($issued['topics'])->toBe(['general', 'private-user-ana'])
        ->and($issued['denied'])->toBe(['private-user-bia', 'bad channel'])
        ->and($claims['mercure']['subscribe'])->toBe(['general', 'private-user-ana']);
});

it('broadcasts to every transport and survives a failing leg', function (): void {
    $memory = new InMemoryRealtimeTransport();
    $broken = new class () implements RealtimeTransportInterface {
        public function name(): string {
            return 'broken';
        }

        public function capabilities(): RealtimeCapabilities {
            return new RealtimeCapabilities(supportsPrivateChannels: true, supportsMultiTopicPublish: true);
        }

        public function publish(RealtimeMessage $message): PublishResult {
            throw RealtimeException::hubUnavailable('broken', 'down');
        }
    };
    $result = (new RealtimeManager(new BroadcastRealtimeTransport([$broken, $memory])))->publish(new RealtimeMessage(['t'], 'e', private: true));

    expect($result->accepted)->toBeTrue()
        ->and($result->meta['legs'])->toBe(['broken' => 'failed', 'in_memory' => 'memory'])
        ->and($memory->published())->toHaveCount(1);

    (new BroadcastRealtimeTransport([$broken]))->publish(new RealtimeMessage(['t'], 'e'));
})->throws(RealtimeException::class);

it('issues RFC 9068 access tokens for the current Mercure hub when an audience is given', function (): void {
    $decode = static fn (string $jwt, int $i): array => json_decode(base64_decode(strtr(explode('.', $jwt)[$i], '-_', '+/')), true);
    $service = new RealtimeJwtService('s', 60, 'https://api', 'https://hub/.well-known/mercure');
    $subscriber = $service->createSubscriberToken(['private-user-ana'], null, ['sub' => 'ana']);
    $publisher = $service->createPublisherToken(['*']);
    $claims = $decode($subscriber, 1);

    expect($decode($subscriber, 0)['typ'])->toBe('at+jwt')
        ->and($claims['aud'])->toBe('https://hub/.well-known/mercure')
        ->and($claims['iss'])->toBe('https://api')
        ->and($claims['sub'])->toBe('ana')
        ->and($claims)->not->toHaveKey('mercure')
        ->and($claims['authorization_details'])->toBe([[
            'type' => 'https://mercure.rocks/authorization-detail',
            'actions' => ['subscribe'],
            'topics' => [['match' => 'private-user-ana']],
        ]])
        ->and($decode($publisher, 1)['authorization_details'][0]['actions'])->toBe(['publish'])
        ->and($decode($publisher, 1)['jti'])->not->toBe($claims['jti']);
});
