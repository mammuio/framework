<?php

declare(strict_types=1);

use Mammu\Monitor\Config;
use Mammu\Monitor\Sampler;

function monitorSampler(float $sample = 0.1): Sampler {
    return new Sampler(Config::fromArray(['enabled' => true, 'sample' => ['normal' => $sample]]));
}

it('always keeps errors, exceptions and slow requests with weight 1', function (): void {
    $sampler = monitorSampler();

    expect($sampler->weight(500, 10, rand: 0.99))->toBe(1.0)
        ->and($sampler->weight(503, 10, rand: 0.99))->toBe(1.0)
        ->and($sampler->weight(200, 10, true, rand: 0.99))->toBe(1.0)
        ->and($sampler->weight(200, 1000, rand: 0.99))->toBe(1.0)
        ->and($sampler->weight(200, 10, false, 200.0, 0.99))->toBe(1.0);
});

it('keeps a sampled normal request with weight 1/p', function (): void {
    expect(monitorSampler()->weight(200, 10, rand: 0.05))->toBe(10.0);
});

it('drops a normal request outside the sample', function (): void {
    $sampler = monitorSampler();

    expect($sampler->weight(200, 10, rand: 0.1))->toBeNull()
        ->and($sampler->weight(200, 10, rand: 0.9))->toBeNull();
});

it('never divides by zero when sample.normal is 0', function (): void {
    expect(monitorSampler(0.0)->weight(200, 10, rand: 0.0))->toBeNull();
});

it('keeps everything with sample.normal 1', function (): void {
    expect(monitorSampler(1.0)->weight(200, 10, rand: 0.99))->toBe(1.0);
});
