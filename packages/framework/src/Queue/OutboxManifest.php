<?php

declare(strict_types=1);

namespace Mammu\Queue;

use InvalidArgumentException;
use LogicException;
use PDO;
use RuntimeException;
use Throwable;

/**
 * Inventory of an origin snapshot; never constitutes deletion authorization.
 */
final class OutboxManifest {
    public function __construct(private readonly PDO $source) {
    }

    /**
     * @return array<string, mixed>
     */
    public function capture(string $sourceId, string $generation, string $destinationId, int $limit = 10000): array {
        foreach ([$sourceId, $generation, $destinationId] as $identity) {
            if (preg_match('/\A[a-zA-Z0-9][a-zA-Z0-9_.:-]{0,127}\z/D', $identity) !== 1) {
                throw new InvalidArgumentException('Invalid manifest identity.');
            }
        }
        if ($limit < 1 || $limit > 100000) {
            throw new InvalidArgumentException('Invalid manifest limit.');
        }
        if ($this->source->inTransaction()) {
            throw new LogicException('Manifest requires a dedicated PDO without an active external transaction.');
        }

        Connection::check($this->source);
        // Consistent snapshot without write locks. Does not fence writers/relays.
        $this->source->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        $this->source->beginTransaction();

        try {
            $stmt = $this->source->query('SELECT id,envelope,delivered_at FROM mammu_queue_outbox ORDER BY id LIMIT ' . ($limit + 1));
            if ($stmt === false) {
                throw new RuntimeException('Failed to query outbox.');
            }
            try {
                $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
            } finally {
                $stmt->closeCursor();
            }

            if (count($rows) > $limit) {
                throw new RuntimeException('Manifest exceeds limit; no partial set is emitted.');
            }

            $entries = [];
            foreach ($rows as $row) {
                if ($row['delivered_at'] === null) {
                    throw new LogicException('Origin contains pending or uncertain publications.');
                }
                $envelope = json_decode((string) $row['envelope'], true, 64, JSON_THROW_ON_ERROR);
                if (!is_array($envelope) || ($envelope['id'] ?? null) !== $row['id']) {
                    throw new LogicException('Entry identity diverges from envelope.');
                }
                // Same representation used by publishOutbox in both targets.
                $entries[] = [
                    'id' => $row['id'],
                    'fingerprint' => hash('sha256', json_encode($envelope, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION)),
                ];
            }

            if (!$this->source->commit()) {
                throw new RuntimeException('Failed to commit manifest snapshot.');
            }
        } catch (Throwable $error) {
            if ($this->source->inTransaction()) {
                $this->source->rollBack();
            }
            throw $error;
        }

        $content = [
            'format' => 'psf-outbox-manifest-v1',
            'sourceId' => $sourceId,
            'generation' => $generation,
            'destinationId' => $destinationId,
            'entries' => $entries,
        ];

        return $content + [
            'digest' => hash('sha256', json_encode($content, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)),
            'capturedAt' => gmdate('Y-m-d\TH:i:s\Z'),
            'authorizesCompaction' => false,
        ];
    }

    /**
     * Exclusive creation; never overwrites previous evidence. Failure leaves no partial file.
     *
     * @param array<string, mixed> $manifest
     */
    public static function save(array $manifest, string $path): void {
        $json = json_encode($manifest, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
        $mask = umask(0077);
        try {
            $file = @fopen($path, 'x');
        } finally {
            umask($mask);
        }

        if ($file === false) {
            throw new RuntimeException('Could not create exclusive manifest file.');
        }

        try {
            $offset = 0;
            $length = strlen($json);
            while ($offset < $length) {
                $written = fwrite($file, substr($json, $offset));
                if ($written === false || $written === 0) {
                    throw new RuntimeException('Failed to write manifest.');
                }
                $offset += $written;
            }
            if (!fflush($file) || !fsync($file)) {
                throw new RuntimeException('Failed to persist manifest.');
            }
        } catch (Throwable $error) {
            fclose($file);
            unlink($path);
            throw $error;
        }

        fclose($file);
    }
}
