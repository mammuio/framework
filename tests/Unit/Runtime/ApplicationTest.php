<?php

declare(strict_types=1);

use Mammu\Foundation\ConfigRepository;
use Mammu\Foundation\Container;
use Mammu\Runtime\Application;
use Mammu\Runtime\RequestScope;
use Mammu\Runtime\ResettableInterface;

it('executes consecutive isolated requests and resets scoped container services', function (): void {
    $config = ConfigRepository::fromArray(['settings' => ['debug' => false]]);
    $container = new Container();
    $container->scoped('reqState', static fn (): object => new class () implements ResettableInterface {
        public string $user = 'anonymous';

        public function reset(): void {
            $this->user = 'anonymous';
        }
    });

    $app = new Application($config, $container);
    $responses = [];

    $app->run(function (Application $application): array {
        expect(RequestScope::active())->toBeTrue();
        $state = $application->container()->make('reqState');
        $state->user = 'alice';
        echo 'buffered:';

        return ['body' => $state->user, 'status' => 200, 'headers' => ['X-Test' => '1']];
    }, function (array $response) use (&$responses): void {
        $responses[] = $response;
    });

    $app->run(function (Application $application): array {
        $state = $application->container()->make('reqState');

        return ['body' => $state->user, 'status' => 200, 'headers' => []];
    }, function (array $response) use (&$responses): void {
        $responses[] = $response;
    });

    expect(RequestScope::active())->toBeFalse()
        ->and($responses)->toHaveCount(2)
        ->and($responses[0]['body'])->toBe('buffered:alice')
        ->and($responses[0]['status'])->toBe(200)
        ->and($responses[1]['body'])->toBe('anonymous');
});

it('handles uncaught exceptions cleanly without leaking internal messages in non-debug mode', function (): void {
    $config = ConfigRepository::fromArray(['settings' => ['debug' => false]]);
    $app = new Application($config, new Container());
    $captured = null;

    $app->run(function (): never {
        echo 'partial output that must be discarded';
        throw new RuntimeException('Secret failure');
    }, function (array $response) use (&$captured): void {
        $captured = $response;
    });

    expect(RequestScope::active())->toBeFalse()
        ->and($captured)->not->toBeNull()
        ->and($captured['status'])->toBe(500)
        ->and($captured['body'])->toBe('{"message":"Internal server error"}');
});
