<?php

declare(strict_types=1);

use Mammu\Support\CloudStorage;

it('targets R2 by default and another S3-compatible endpoint when configured', function (): void {
    if (!class_exists('Aws\\S3\\S3Client')) {
        $this->markTestSkipped('aws/aws-sdk-php is not installed.');
    }
    $base = ['provider' => 'R2', 'bucket' => 'b', 'accountId' => 'acc', 'accessKeyId' => 'k', 'accessKeySecret' => 's'];

    $r2 = (new CloudStorage($base))->connect();
    $local = (new CloudStorage($base + ['endpoint' => 'http://127.0.0.1:9000']))->connect();

    expect((string) $r2->getEndpoint())->toBe('https://acc.r2.cloudflarestorage.com')
        ->and((string) $local->getEndpoint())->toBe('http://127.0.0.1:9000');
});
