<?php

declare(strict_types=1);

use Mammu\Support\CloudStorage;
use Mammu\Support\Device;
use Mammu\Support\Webview;

it('inspects consecutive agents without retaining request state', function (): void {
    $device = new Device(static fn (string $agent): array => ['device' => ['name' => $agent]]);
    expect($device->getInfo(null, ['HTTP_USER_AGENT' => 'first']))->toBe([
        'device' => ['name' => 'first'], 'framework' => true,
    ])->and($device->getInfo('second'))->toBe([
        'device' => ['name' => 'second'], 'framework' => false,
    ])->and($device->getInfo(null, []))->toBe([]);
});

it('preserves storage protocol fields and pagination', function (): void {
    $calls = [];
    $storage = new CloudStorage(
        ['provider' => 'R2', 'bucket' => 'test'],
        function (string $method, array $parameters) use (&$calls): array {
            $calls[] = [$method, $parameters];

            return ['Contents' => [['Key' => 'a', 'Size' => 3, 'LastModified' => 'today']],
                'NextContinuationToken' => 'next', 'IsTruncated' => true];
        },
    );
    expect($storage->listObjects('previous', 10))->toBe([
        'keys' => [['key' => 'a', 'size' => 3, 'lastModified' => 'today']],
        'nextContinuationToken' => 'next', 'isTruncated' => true,
    ])->and($calls[0])->toBe(['listObjectsV2', ['Bucket' => 'test', 'MaxKeys' => 10, 'ContinuationToken' => 'previous']]);
    $storage->putObject('a', 'hello');
    expect($calls[1][1]['Body'])->toBe('hello')->and($calls[1][1]['ContentType'])->toBe('text/plain');
    expect($storage->getObject('a', '/tmp/output'))->toBe('/tmp/output')
        ->and($storage->deleteObject('a'))->toBeTrue();
    expect(fn () => $storage->listObjects(null, 1001))->toThrow(InvalidArgumentException::class);
});

it('closes upload streams on transport failure and preserves the exception', function (): void {
    $stream = null;
    $failure = new RuntimeException('transport failed');
    $storage = new CloudStorage(
        ['provider' => 'R2', 'bucket' => 'test'],
        function (string $method, array $parameters) use (&$stream, $failure): array {
            $stream = $parameters['Body'];
            throw $failure;
        },
    );
    try {
        $storage->putObject('a', __FILE__, filetype: 'path');
        test()->fail('Transport failure must propagate.');
    } catch (RuntimeException $exception) {
        expect($exception)->toBe($failure)->and(is_resource($stream))->toBeFalse();
    }
});

it('renders templates repeatedly and restores output buffers after failure', function (): void {
    $root = sys_get_temp_dir() . '/mammu-views-' . bin2hex(random_bytes(6));
    mkdir($root . '/theme/pages', 0777, true);
    file_put_contents($root . '/theme/ThemeAssets.php', '<?php return ["css" => ["theme.css"], "precontent" => "layout.php"];');
    file_put_contents($root . '/theme/layout.php', '<main>---CONTENT---</main>');
    file_put_contents($root . '/theme/pages/test.php', '<?php echo $data["name"];');
    file_put_contents($root . '/theme/pages/fail.php', '<?php ob_start(); echo "partial"; throw new RuntimeException("view failure");');
    try {
        $view = new Webview($root, 'theme');
        expect($view->renderize('<title>', 'test', data: ['name' => 'first']))
            ->toContain('<title>&lt;title&gt;</title>', '<main>first</main>', 'theme.css')
            ->and($view->renderize('Again', 'test', data: ['name' => 'second']))
            ->toContain('<main>second</main>')->not->toContain('first');
        $level = ob_get_level();
        expect(fn () => $view->renderize('', 'fail'))->toThrow(RuntimeException::class)
            ->and(ob_get_level())->toBe($level);
        expect(fn () => $view->renderize('', '../../outside'))->toThrow(InvalidArgumentException::class);
    } finally {
        foreach (['ThemeAssets.php', 'layout.php', 'pages/test.php', 'pages/fail.php'] as $file) {
            unlink($root . '/theme/' . $file);
        }
        rmdir($root . '/theme/pages');
        rmdir($root . '/theme');
        rmdir($root);
    }
});
