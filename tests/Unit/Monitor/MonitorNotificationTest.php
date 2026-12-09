<?php

declare(strict_types=1);

use Mammu\Monitor\Config;
use Mammu\Monitor\Monitor;
use Mammu\Monitor\Notification\Notification;
use Mammu\Monitor\Notification\NotifierInterface;
use Tests\Fixtures\Monitor\SpySink;

it('recreates stateful notifiers between consecutive requests', function (): void {
    $received = [];
    $factory = new class () implements NotifierInterface {
        private int $count = 0;

        public function __construct(private readonly array $options = []) {
        }

        public function notify(Notification $notification): void {
            ($this->options['receive'])(++$this->count, $notification->status);
        }
    };
    $config = Config::fromArray([
        'enabled' => true,
        'sample' => ['normal' => 1],
        'notifiers' => ['test' => [
            'class' => $factory::class,
            'throttleSeconds' => 0,
            'options' => ['receive' => function (int $count, int $status) use (&$received): void {
                $received[] = [$count, $status];
            }],
        ]],
    ]);
    $monitor = new Monitor($config, sink: new SpySink(), finisher: static function (): void {});

    $monitor->boot('GET');
    $monitor->flush(500);
    $monitor->boot('GET');
    $monitor->flush(503);

    expect($received)->toBe([[1, 500], [1, 503]]);
});
