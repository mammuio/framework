<?php

declare(strict_types=1);

namespace Mammu\Support;

use Closure;
use finfo;
use InvalidArgumentException;
use Mammu\Foundation\ConfigRepository;
use Mammu\Monitor\ExternalTarget;
use Mammu\Monitor\Monitor;
use RuntimeException;

/** R2 storage with explicit configuration and an injectable SDK operation boundary. */
final class CloudStorage {
    /** @var Closure(string, array<string, mixed>): array<string, mixed> */
    private readonly Closure $operation;

    /**
     * @param array<string, mixed> $config
     * @param callable(string, array<string, mixed>): array<string, mixed>|null $operation
     */
    public function __construct(
        private readonly array $config,
        ?callable $operation = null,
        private readonly ?Monitor $monitor = null,
    ) {
        if (strtoupper((string) ($config['provider'] ?? '')) !== 'R2' || empty($config['bucket'])) {
            throw new InvalidArgumentException('R2 provider and bucket are required.');
        }
        $this->operation = $operation === null
            ? fn (string $method, array $parameters): array => $this->connect()->{$method}($parameters)->toArray()
            : Closure::fromCallable($operation);
    }

    public static function fromConfig(ConfigRepository $config, ?Monitor $monitor = null): self {
        $aws = $config->get('aws');
        if (!is_array($aws)) {
            throw new InvalidArgumentException('Storage configuration is missing.');
        }

        return new self($aws, monitor: $monitor);
    }

    public function connect(): object {
        $clientClass = 'Aws\\S3\\S3Client';
        if (!class_exists($clientClass)) {
            throw new RuntimeException('Install aws/aws-sdk-php to use R2 storage.');
        }
        foreach (['accountId', 'accessKeyId', 'accessKeySecret'] as $key) {
            if (empty($this->config[$key])) {
                throw new InvalidArgumentException('Storage credentials are incomplete.');
            }
        }

        // `endpoint` points the client at another S3-compatible server (a local MinIO for tests); R2 by default.
        $endpoint = isset($this->config['endpoint']) && is_string($this->config['endpoint']) && $this->config['endpoint'] !== ''
            ? $this->config['endpoint']
            : 'https://' . $this->config['accountId'] . '.r2.cloudflarestorage.com';

        return new $clientClass([
            'region' => 'auto', 'version' => 'latest',
            'endpoint' => $endpoint,
            'use_path_style_endpoint' => $endpoint !== 'https://' . $this->config['accountId'] . '.r2.cloudflarestorage.com',
            'credentials' => [
                'key' => $this->config['accessKeyId'], 'secret' => $this->config['accessKeySecret'],
            ],
        ]);
    }

    /** @return array<string, mixed> */
    public function putObject(
        string $filename,
        string $content,
        string $acl = 'public-read',
        string $filetype = 'binary',
    ): array {
        if (!in_array($filetype, ['binary', 'path'], true)) {
            throw new InvalidArgumentException('Storage file type must be binary or path.');
        }
        $stream = null;
        if ($filetype === 'path') {
            $stream = @fopen($content, 'rb');
            if ($stream === false) {
                throw new RuntimeException('Unable to open storage upload.');
            }
        }
        try {
            $mime = new finfo(FILEINFO_MIME_TYPE);

            return $this->invoke('putObject', [
                'Key' => $filename, 'Body' => $stream ?? $content, 'ACL' => $acl,
                'ContentType' => ($stream !== null ? $mime->file($content) : $mime->buffer($content))
                    ?: 'application/octet-stream',
            ]);
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }
    }

    public function getObject(string $filename, string $saveTo): string {
        $this->invoke('getObject', ['Key' => $filename, 'SaveAs' => $saveTo]);

        return $saveTo;
    }

    public function deleteObject(string $filename): bool {
        $this->invoke('deleteObject', ['Key' => $filename]);

        return true;
    }

    /** @return array{keys: list<array<string, mixed>>, nextContinuationToken: mixed, isTruncated: bool} */
    public function listObjects(?string $continuationToken = null, int $maxKeys = 1000): array {
        if ($maxKeys < 1 || $maxKeys > 1000) {
            throw new InvalidArgumentException('Storage page size must be between 1 and 1000.');
        }
        $parameters = ['MaxKeys' => $maxKeys];
        if ($continuationToken !== null) {
            $parameters['ContinuationToken'] = $continuationToken;
        }
        $result = $this->invoke('listObjectsV2', $parameters);
        $keys = [];
        foreach ($result['Contents'] ?? [] as $item) {
            $keys[] = ['key' => $item['Key'], 'size' => (int) $item['Size'], 'lastModified' => $item['LastModified']];
        }

        return [
            'keys' => $keys, 'nextContinuationToken' => $result['NextContinuationToken'] ?? null,
            'isTruncated' => (bool) ($result['IsTruncated'] ?? false),
        ];
    }

    /**
     * @param array<string, mixed> $parameters
     * @return array<string, mixed>
     */
    private function invoke(string $method, array $parameters): array {
        $call = fn (): array => ($this->operation)($method, ['Bucket' => $this->config['bucket']] + $parameters);

        return $this->monitor === null ? $call() : $this->monitor->trackExternal(
            'storage',
            ExternalTarget::storage('R2', $method),
            $call,
            static fn (array $result): int => (int) ($result['@metadata']['statusCode'] ?? 200),
        );
    }
}
