<?php

declare(strict_types=1);

namespace Mammu\Queue;

use Closure;
use InvalidArgumentException;
use LogicException;
use PDO;
use PDOStatement;
use RuntimeException;
use Throwable;

/**
 * Persisted root of fencing, catalog, and audit, outside origin/queue restores.
 */
final class OutboxControl {
    private string $authorityId;

    public function __construct(private readonly PDO $pdo) {
        Connection::check($pdo);
        if ($pdo->inTransaction()) {
            throw new LogicException('Authority requires a dedicated PDO.');
        }
        $id = $this->query('SELECT authority_id FROM mammu_queue_outbox_authority WHERE singleton=1')->fetchColumn();
        if (!is_string($id) || preg_match('/\A[a-f0-9]{32}\z/', $id) !== 1) {
            throw new RuntimeException('Authority not installed.');
        }
        $this->authorityId = $id;
    }

    /**
     * @param array<string, mixed> $config
     */
    public static function isConfigured(array $config = []): bool {
        $key = Config::fromArray($config, false)['outboxControlDatabase'] ?? null;

        return $key !== null;
    }

    /**
     * @param array<string, mixed> $config
     * @param array<string, mixed> $dbConfigs
     */
    public static function configured(array $config = [], array $dbConfigs = []): self {
        $key = Config::fromArray($config, false)['outboxControlDatabase'] ?? null;
        if (!is_string($key) || $key === '') {
            throw new LogicException('Configure settings.queue.outboxControlDatabase for the original authority.');
        }

        $dbConfig = is_array($dbConfigs[$key] ?? null) ? $dbConfigs[$key] : null;

        return new self(Connection::open($dbConfig));
    }

    public static function identityName(string $name): void {
        if (preg_match('/\A[a-zA-Z0-9][a-zA-Z0-9_.:-]{0,127}\z/', $name) !== 1) {
            throw new InvalidArgumentException('Invalid control identity name.');
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function registerDestination(string $id, OutboxReceiptStore $target, string $actor, string $reason): array {
        self::identityName($id);
        self::actor($actor, $reason);
        $location = $target->outboxLocation();

        /** @var array<string, mixed> */
        return $this->transaction(function () use ($id, $location, $actor, $reason): array {
            $existing = $this->query('SELECT binding FROM mammu_queue_outbox_destinations WHERE id=? FOR UPDATE', [$id])->fetchColumn();
            if (is_string($existing) && $existing !== '') {
                /** @var array<string, mixed> $binding */
                $binding = json_decode($existing, true, 64, JSON_THROW_ON_ERROR);
                if ($binding['location'] !== $location) {
                    throw new LogicException('Destination already bound to another location.');
                }

                return $binding;
            }

            $binding = [
                'authorityId' => $this->authorityId,
                'destinationId' => $id,
                'location' => $location,
                'token' => bin2hex(random_bytes(16)),
            ];
            $this->query('INSERT INTO mammu_queue_outbox_destinations VALUES (?,?)', [$id, json_encode($binding, JSON_THROW_ON_ERROR)]);
            $this->audit('destination', compact('id', 'actor', 'reason'));

            return $binding;
        });
    }

    /**
     * @param array<string, mixed> $binding
     *
     * @return array<string, mixed>
     */
    public function registerGeneration(array $binding, string $sourceId, string $actor, string $reason): array {
        self::identityName($sourceId);
        self::actor($actor, $reason);

        /** @var array<string, mixed> */
        return $this->transaction(function () use ($binding, $sourceId, $actor, $reason): array {
            $this->destination($binding);
            $identity = [
                'binding' => $binding,
                'sourceId' => $sourceId,
                'generation' => bin2hex(random_bytes(16)),
            ];
            $this->query(
                "INSERT INTO mammu_queue_outbox_generations VALUES (?,?,?,'active',?,'{}')",
                [$binding['destinationId'], $sourceId, $identity['generation'], json_encode($identity, JSON_THROW_ON_ERROR)],
            );
            $this->audit('generation', compact('identity', 'actor', 'reason'));

            return $identity;
        });
    }

    /**
     * @param array<string, mixed> $identity
     */
    public function bindSource(PDO $source, array $identity, string $actor, string $reason): void {
        self::actor($actor, $reason);
        $this->separate($source);
        if ($source->inTransaction()) {
            throw new LogicException('Binding requires a dedicated PDO.');
        }

        $source->beginTransaction();
        try {
            $stmt = $source->query('SELECT identity FROM mammu_queue_outbox_identity WHERE singleton=1 FOR UPDATE');
            $local = $stmt !== false ? $stmt->fetchColumn() : false;
            if ($local === false) {
                throw new RuntimeException('Identity schema missing; run queue:outbox:install.');
            }
            if ($local !== null && json_decode((string) $local, true, 64, JSON_THROW_ON_ERROR) == $identity) {
                $this->assertWriter($identity);
                $source->commit();
                $this->transaction(fn () => $this->audit('source_bound', ['identity' => $identity, 'actor' => $actor, 'reason' => $reason]));

                return;
            }
            $countStmt = $source->query('SELECT COUNT(*) FROM mammu_queue_outbox');
            if ($countStmt !== false && (int) $countStmt->fetchColumn() !== 0) {
                throw new LogicException('Binding requires an empty origin; drain and archive/prune existing entries.');
            }

            $this->transaction(function () use ($local, $identity, $actor, $reason): void {
                $row = $this->generation($identity);
                if ($row['state'] !== 'active') {
                    throw new LogicException('New origin requires an active generation.');
                }
                if ($local !== null) {
                    /** @var array<string, mixed> $oldIdentity */
                    $oldIdentity = json_decode((string) $local, true, 64, JSON_THROW_ON_ERROR);
                    $old = $this->generation($oldIdentity);
                    if (!in_array($old['state'], ['retired', 'quarantined'], true)) {
                        throw new LogicException('Previous generation not yet closed.');
                    }
                }
                $this->audit('source_bind_intent', compact('identity', 'actor', 'reason'));
            });

            $update = $source->prepare('UPDATE mammu_queue_outbox_identity SET identity=?,frozen=0 WHERE singleton=1');
            $update->execute([json_encode($identity, JSON_THROW_ON_ERROR)]);
            $update->closeCursor();
            $source->commit();
            $this->transaction(fn () => $this->audit('source_bound', ['identity' => $identity, 'actor' => $actor, 'reason' => $reason]));
        } catch (Throwable $error) {
            // @phpstan-ignore if.alwaysFalse
            if ($source->inTransaction()) {
                $source->rollBack();
            }
            throw $error;
        }
    }

    public function validateTarget(PDO $target): void {
        $this->separate($target);
    }

    /**
     * @param array<string, mixed> $binding
     */
    public function assertBinding(array $binding): void {
        $this->transaction(fn () => $this->destination($binding));
    }

    /**
     * @param array<string, mixed> $document
     */
    public static function digest(array $document): string {
        $sort = static function (mixed $value) use (&$sort): mixed {
            if (!is_array($value)) {
                return $value;
            }
            if (!array_is_list($value)) {
                ksort($value, SORT_STRING);
            }
            foreach ($value as &$item) {
                $item = $sort($item);
            }

            return $value;
        };

        return hash('sha256', json_encode($sort($document), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION));
    }

    /**
     * @param array<string, mixed> $identity
     */
    public function assertWriter(array $identity): void {
        $this->transaction(function () use ($identity): void {
            if ($this->generation($identity)['state'] !== 'active') {
                throw new LogicException('Generation not active; write refused.');
            }
        });
    }

    /**
     * Authority lock spans target commit, including Redis CAS.
     *
     * @param array<string, mixed>|null $binding
     * @param array<string, mixed> $envelope
     * @param array<string, mixed> $config
     * @param array<string, mixed> $dbConfigs
     */
    public static function publish(
        ?array $binding,
        array $envelope,
        Closure $commit,
        array $config = [],
        array $dbConfigs = [],
    ): mixed {
        if ($binding === null) {
            if (self::isConfigured($config) || isset($envelope['outboxIdentity'])) {
                throw new LogicException('Target without binding; controlled publication refused.');
            }

            return $commit();
        }

        $control = self::configured($config, $dbConfigs);

        return $control->transaction(function () use ($control, $binding, $envelope, $commit): mixed {
            $identity = $envelope['outboxIdentity'] ?? null;
            if (!is_array($identity) || ($identity['binding'] ?? null) != $binding) {
                throw new LogicException('Legacy envelope or divergent target refused by fencing.');
            }
            $row = $control->generation($identity);
            if (!in_array($row['state'], ['active', 'frozen'], true)) {
                throw new LogicException('Generation closed/quarantined; replay refused.');
            }

            return $commit();
        });
    }

    /**
     * @return array<string, mixed>
     */
    public function freeze(PDO $source, string $actor, string $reason): array {
        self::actor($actor, $reason);
        $this->separate($source);
        if ($source->inTransaction()) {
            throw new LogicException('Freeze requires a dedicated PDO.');
        }

        $source->beginTransaction();
        try {
            $stmt = $source->query('SELECT identity FROM mammu_queue_outbox_identity WHERE singleton=1 FOR UPDATE');
            $raw = $stmt !== false ? $stmt->fetchColumn() : false;
            if (!is_string($raw) || $raw === '') {
                throw new LogicException('Origin not bound.');
            }

            /** @var array<string, mixed> $identity */
            $identity = json_decode($raw, true, 64, JSON_THROW_ON_ERROR);
            $this->transaction(function () use ($identity, $actor, $reason): void {
                $row = $this->generation($identity, 'FOR UPDATE');
                if (!in_array($row['state'], ['active', 'frozen'], true)) {
                    throw new LogicException('Generation closed/quarantined.');
                }
                $this->setState($identity, 'frozen');
                $this->audit('frozen', compact('identity', 'actor', 'reason'));
            });
            $source->exec('UPDATE mammu_queue_outbox_identity SET frozen=1 WHERE singleton=1');
            $source->commit();

            return $identity;
        } catch (Throwable $error) {
            // @phpstan-ignore if.alwaysFalse
            if ($source->inTransaction()) {
                $source->rollBack();
            }
            throw $error;
        }
    }

    /**
     * Does not reopen generations; new generation requires explicit bind after origin review.
     *
     * @param array<string, mixed> $identity
     */
    public function quarantine(array $identity, string $actor, string $reason): void {
        self::actor($actor, $reason);
        $this->transaction(function () use ($identity, $actor, $reason): void {
            if ($this->generation($identity, 'FOR UPDATE')['state'] !== 'retired') {
                $this->setState($identity, 'quarantined');
            }
            $this->audit('quarantined', compact('identity', 'actor', 'reason'));
        });
    }

    /**
     * @param array<string, mixed> $identity
     * @param array<string, mixed> $inventory
     */
    public function inventory(array $identity, array $inventory, string $actor, string $reason): void {
        self::actor($actor, $reason);
        if (
            ($inventory['complete'] ?? null) !== true
            || ($inventory['replayPolicy'] ?? '') !== 'deny-retired-generation'
            || !isset($inventory['artifacts'])
            || !is_array($inventory['artifacts'])
            || !array_is_list($inventory['artifacts'])
            || count($inventory['artifacts']) > 1000
        ) {
            throw new InvalidArgumentException('Closed inventory and replay policy are required.');
        }

        $ids = [];
        foreach ($inventory['artifacts'] as $item) {
            if (
                !is_array($item)
                || !in_array($item['kind'] ?? '', ['backup', 'replica', 'export', 'replay'], true)
                || ($item['disposition'] ?? '') !== 'quarantined'
                || !is_string($item['id'] ?? null)
                || !is_string($item['evidence'] ?? null)
                || trim($item['evidence']) === ''
                || strlen($item['evidence']) > 1024
            ) {
                throw new InvalidArgumentException('Artifact requires evidence reference and quarantine disposition.');
            }
            self::identityName($item['id']);
            if (isset($ids[$item['id']])) {
                throw new InvalidArgumentException('Duplicate artifact.');
            }
            $ids[$item['id']] = true;
        }

        $this->transaction(function () use ($identity, $inventory, $actor, $reason): void {
            $row = $this->generation($identity, 'FOR UPDATE');
            if (!in_array($row['state'], ['active', 'frozen'], true)) {
                throw new LogicException('Inventory closed.');
            }
            $this->query(
                'UPDATE mammu_queue_outbox_generations SET inventory=? WHERE destination_id=? AND source_id=? AND generation=?',
                [json_encode($inventory, JSON_THROW_ON_ERROR), $identity['binding']['destinationId'], $identity['sourceId'], $identity['generation']],
            );
            $this->audit('inventory', compact('identity', 'inventory', 'actor', 'reason'));
        });
    }

    /**
     * @return array<string, mixed>
     */
    public function certify(
        PDO $source,
        OutboxReceiptStore $target,
        string $operationId,
        string $actor,
        string $reason,
        int $limit = 10000,
    ): array {
        self::actor($actor, $reason);
        self::operationId($operationId);
        $this->separate($source);
        // operationId is the resumption key after proof commit, without re-capturing origin.
        $existing = $this->certificate($operationId);
        if ($source->inTransaction()) {
            throw new LogicException('Certification requires a dedicated PDO.');
        }
        $stmt = $source->query('SELECT identity,frozen FROM mammu_queue_outbox_identity WHERE singleton=1');
        $local = $stmt !== false ? $stmt->fetch(PDO::FETCH_ASSOC) : false;
        if (!is_array($local) || !$local['identity'] || !$local['frozen']) {
            throw new LogicException('Certification requires a frozen origin.');
        }

        /** @var array<string, mixed> $identity */
        $identity = json_decode((string) $local['identity'], true, 64, JSON_THROW_ON_ERROR);
        if ($existing !== null) {
            if ($existing['identity'] != $identity || $target->outboxBinding() != $identity['binding']) {
                throw new LogicException('operationId already used for another set.');
            }

            return $existing;
        }

        $manifest = (new OutboxManifest($source))->capture(
            (string) $identity['sourceId'],
            (string) $identity['generation'],
            (string) $identity['binding']['destinationId'],
            $limit,
        );

        /** @var array<string, mixed> */
        return $this->transaction(function () use ($identity, $manifest, $target, $operationId, $actor, $reason): array {
            $row = $this->generation($identity, 'FOR UPDATE');
            if ($row['state'] !== 'frozen') {
                throw new LogicException('Certification requires a frozen generation.');
            }
            $inventory = json_decode((string) $row['inventory'], true, 64, JSON_THROW_ON_ERROR);
            if (!is_array($inventory) || ($inventory['complete'] ?? null) !== true) {
                throw new LogicException('Closed inventory not yet recorded.');
            }
            if ($target->outboxBinding() != $identity['binding']) {
                throw new LogicException('Divergent certificate target.');
            }
            $target->verifyOutboxReceipts($identity, $manifest['entries']);

            $certificate = [
                'format' => 'psf-outbox-certificate-v1',
                'operationId' => $operationId,
                'identity' => $identity,
                'manifest' => $manifest,
                'inventory' => $inventory,
                'actor' => $actor,
                'reason' => $reason,
                'createdAt' => gmdate('Y-m-d\TH:i:s\Z'),
                'executorVersion' => 'psf-outbox-control-v1',
            ];
            $certificate['digest'] = self::digest($certificate);

            $this->query(
                'INSERT INTO mammu_queue_outbox_certificates (operation_id,certificate,created_at) VALUES (?,?,UTC_TIMESTAMP(6))',
                [$operationId, json_encode($certificate, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION)],
            );
            $this->setState($identity, 'retired');
            $this->audit('certified', [
                'actor' => $actor,
                'reason' => $reason,
                'digest' => $certificate['digest'],
                'entries' => count($manifest['entries']),
            ], $operationId);

            return $certificate;
        });
    }

    /**
     * @return array<string, mixed>|null
     */
    public function certificate(string $operationId): ?array {
        self::operationId($operationId);
        $row = $this->query('SELECT certificate FROM mammu_queue_outbox_certificates WHERE operation_id=?', [$operationId])->fetchColumn();
        if (!is_string($row) || $row === '') {
            return null;
        }

        /** @var array<string, mixed> $decoded */
        $decoded = json_decode($row, true, 64, JSON_THROW_ON_ERROR);

        return $decoded;
    }

    public function confirmCertificateCopy(string $operationId, string $path, string $actor, string $reason): void {
        self::operationId($operationId);
        self::actor($actor, $reason);
        $size = filesize($path);
        if ($size === false || $size > 33554432) {
            throw new RuntimeException('Certificate copy missing or too large.');
        }
        $bytes = file_get_contents($path);
        if ($bytes === false) {
            throw new RuntimeException('Certificate copy unreadable.');
        }
        $copy = json_decode($bytes, true, 64, JSON_THROW_ON_ERROR);

        $this->transaction(function () use ($operationId, $copy, $actor, $reason): void {
            $raw = $this->query('SELECT certificate FROM mammu_queue_outbox_certificates WHERE operation_id=? FOR UPDATE', [$operationId])->fetchColumn();
            if (!is_string($raw) || $raw === '' || !is_array($copy)) {
                throw new LogicException('Certificate does not exist or copy is invalid.');
            }
            $certificate = json_decode($raw, true, 64, JSON_THROW_ON_ERROR);
            if (!is_array($certificate) || $certificate != $copy || $certificate['actor'] === $actor) {
                throw new LogicException('Divergent copy or review without an independent actor.');
            }
            $this->query('UPDATE mammu_queue_outbox_certificates SET copy_verified=1 WHERE operation_id=?', [$operationId]);
            $this->audit('copy_verified', ['actor' => $actor, 'reason' => $reason, 'digest' => $certificate['digest']], $operationId);
        });
    }

    /**
     * Committed delete without progress is safe to repeat: generation remains closed.
     *
     * @return array<string, mixed>
     */
    public function compact(OutboxReceiptStore $target, string $operationId, int $limit, string $actor, string $reason): array {
        self::actor($actor, $reason);
        self::operationId($operationId);
        if ($limit < 1 || $limit > 1000) {
            throw new InvalidArgumentException('Compaction batch must be between 1 and 1000.');
        }

        /** @var array<string, mixed> */
        return $this->transaction(function () use ($target, $operationId, $limit, $actor, $reason): array {
            $row = $this->query('SELECT * FROM mammu_queue_outbox_certificates WHERE operation_id=? FOR UPDATE', [$operationId])->fetch(PDO::FETCH_ASSOC);
            if (!is_array($row)) {
                throw new LogicException('Certificate does not exist.');
            }
            if (!$row['copy_verified']) {
                throw new LogicException('Persisted certificate copy requires independent review before compacting.');
            }

            /** @var array<string, mixed> $certificate */
            $certificate = json_decode((string) $row['certificate'], true, 64, JSON_THROW_ON_ERROR);
            $digest = (string) $certificate['digest'];
            unset($certificate['digest']);
            if (!hash_equals($digest, self::digest($certificate))) {
                throw new LogicException('Invalid certificate integrity.');
            }

            $identity = $certificate['identity'];
            if ($this->generation($identity)['state'] !== 'retired' || $target->outboxBinding() != $identity['binding']) {
                throw new LogicException('Divergent certificate barrier/target.');
            }

            $entries = $certificate['manifest']['entries'];
            $position = (int) $row['position'];
            if ($position > count($entries)) {
                throw new LogicException('Invalid compaction progress.');
            }

            $batch = array_slice($entries, $position, $limit);
            $target->compactOutboxReceipts($operationId, $identity, $batch);
            $position += count($batch);
            $completed = $position === count($entries);
            $this->query('UPDATE mammu_queue_outbox_certificates SET position=?,completed=? WHERE operation_id=?', [$position, (int) $completed, $operationId]);
            $this->audit('compacted', compact('position', 'completed', 'actor', 'reason'), $operationId);

            return compact('operationId', 'position', 'completed');
        });
    }

    /**
     * Target restore may resurrect receipts; reapplies the same proof without reopening publication.
     */
    public function reconcile(OutboxReceiptStore $target, string $operationId, string $actor, string $reason): void {
        self::actor($actor, $reason);
        self::operationId($operationId);
        $this->transaction(function () use ($target, $operationId, $actor, $reason): void {
            $row = $this->query('SELECT certificate,copy_verified FROM mammu_queue_outbox_certificates WHERE operation_id=? FOR UPDATE', [$operationId])->fetch(PDO::FETCH_ASSOC);
            if (!is_array($row) || !$row['copy_verified']) {
                throw new LogicException('Verified certificate/copy missing.');
            }

            /** @var array<string, mixed> $certificate */
            $certificate = json_decode((string) $row['certificate'], true, 64, JSON_THROW_ON_ERROR);
            $digest = (string) $certificate['digest'];
            unset($certificate['digest']);
            if (!hash_equals($digest, self::digest($certificate))) {
                throw new LogicException('Invalid certificate integrity.');
            }

            $identity = $certificate['identity'];
            if ($this->generation($identity)['state'] !== 'retired' || $target->outboxBinding() != $identity['binding']) {
                throw new LogicException('Divergent barrier/target.');
            }
            $this->query('UPDATE mammu_queue_outbox_certificates SET position=0,completed=0 WHERE operation_id=?', [$operationId]);
            $this->audit('reconcile', compact('actor', 'reason'), $operationId);
        });
    }

    /**
     * Any removal, including direct backend calls, requires proof and a closed generation.
     *
     * @param array<string, mixed> $identity
     * @param array<int|string, mixed> $entries
     * @param array<string, mixed> $config
     * @param array<string, mixed> $dbConfigs
     */
    public static function deleting(
        string $operationId,
        array $identity,
        array $entries,
        Closure $commit,
        array $config = [],
        array $dbConfigs = [],
    ): void {
        if (!array_is_list($entries) || count($entries) > 1000) {
            throw new InvalidArgumentException('Invalid receipt batch.');
        }

        $control = self::configured($config, $dbConfigs);
        $certificate = $control->certificate($operationId);
        if ($certificate === null) {
            throw new LogicException('Certificate does not exist.');
        }
        if (!(int) $control->query('SELECT copy_verified FROM mammu_queue_outbox_certificates WHERE operation_id=?', [$operationId])->fetchColumn()) {
            throw new LogicException('Persisted certificate copy not verified.');
        }

        $digest = (string) $certificate['digest'];
        unset($certificate['digest']);
        if (!hash_equals($digest, self::digest($certificate)) || $certificate['identity'] != $identity) {
            throw new LogicException('Divergent certificate.');
        }

        $allowed = array_column($certificate['manifest']['entries'], 'fingerprint', 'id');
        foreach ($entries as $entry) {
            if (!isset($allowed[$entry['id']]) || $allowed[$entry['id']] !== $entry['fingerprint']) {
                throw new LogicException('Entry outside certified manifest.');
            }
        }

        $control->transaction(function () use ($control, $identity, $operationId, $entries): void {
            if ($control->generation($identity)['state'] !== 'retired') {
                throw new LogicException('Generation not yet closed.');
            }
            $control->audit('delete_intent', ['entries' => $entries, 'executorVersion' => 'psf-outbox-control-v1'], $operationId);
        });

        $control->transaction(function () use ($control, $identity, $commit, $operationId, $entries): void {
            if ($control->generation($identity)['state'] !== 'retired') {
                throw new LogicException('Generation not yet closed.');
            }
            $commit();
            $control->audit('delete_committed', ['count' => count($entries)], $operationId);
        });
    }

    private static function actor(string $actor, string $reason): void {
        if (trim($actor) === '' || strlen($actor) > 128 || trim($reason) === '' || strlen($reason) > 1024) {
            throw new InvalidArgumentException('Explicit actor and reason are required and bounded.');
        }
    }

    private static function operationId(string $id): void {
        if (preg_match('/\A[a-f0-9]{32}\z/', $id) !== 1) {
            throw new InvalidArgumentException('operationId must contain 32 hexadecimal characters.');
        }
    }

    /**
     * @param list<mixed> $args
     */
    private function query(string $sql, array $args = []): PDOStatement {
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($args);

        return $stmt;
    }

    private function transaction(Closure $callback): mixed {
        if ($this->pdo->inTransaction()) {
            throw new LogicException('Authority operation cannot be nested.');
        }
        $this->pdo->beginTransaction();
        try {
            $result = $callback();
            if (!$this->pdo->commit()) {
                throw new RuntimeException('Authority commit refused.');
            }

            return $result;
        } catch (Throwable $error) {
            // @phpstan-ignore if.alwaysFalse
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $error;
        }
    }

    /**
     * @param array<string, mixed> $detail
     */
    private function audit(string $event, array $detail, ?string $operation = null): void {
        $this->query(
            'INSERT INTO mammu_queue_outbox_audit (operation_id,event,detail,created_at) VALUES (?,?,?,UTC_TIMESTAMP(6))',
            [$operation, $event, json_encode($detail, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION)],
        );
    }

    /**
     * @param array<string, mixed> $binding
     */
    private function destination(array $binding, string $lock = 'FOR SHARE'): void {
        if (($binding['authorityId'] ?? null) !== $this->authorityId) {
            throw new LogicException('Divergent authority; restore remains quarantined.');
        }
        $row = $this->query("SELECT binding FROM mammu_queue_outbox_destinations WHERE id=? {$lock}", [$binding['destinationId'] ?? ''])->fetchColumn();
        if (!is_string($row) || $row === '' || json_decode($row, true, 64, JSON_THROW_ON_ERROR) != $binding) {
            throw new LogicException('Unknown or divergent destination binding.');
        }
    }

    /**
     * @param array<string, mixed> $identity
     *
     * @return array<string, mixed>
     */
    private function generation(array $identity, string $lock = 'FOR SHARE'): array {
        $this->destination($identity['binding'] ?? []);
        $row = $this->query(
            "SELECT state,identity,inventory FROM mammu_queue_outbox_generations WHERE destination_id=? AND source_id=? AND generation=? {$lock}",
            [$identity['binding']['destinationId'] ?? '', $identity['sourceId'] ?? '', $identity['generation'] ?? ''],
        )->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row) || json_decode((string) $row['identity'], true, 64, JSON_THROW_ON_ERROR) != $identity) {
            throw new LogicException('Unknown or divergent origin/generation.');
        }

        return $row;
    }

    private function separate(PDO $other): void {
        Connection::check($other);
        $a = $this->query('SELECT @@server_uuid,DATABASE()')->fetch(PDO::FETCH_NUM);
        $bStmt = $other->query('SELECT @@server_uuid,DATABASE()');
        $b = $bStmt !== false ? $bStmt->fetch(PDO::FETCH_NUM) : false;
        if ($a === $b) {
            throw new LogicException('Authority requires a database separate from origin/target.');
        }
    }

    /**
     * @param array<string, mixed> $identity
     */
    private function setState(array $identity, string $state): void {
        $this->query(
            'UPDATE mammu_queue_outbox_generations SET state=? WHERE destination_id=? AND source_id=? AND generation=?',
            [$state, $identity['binding']['destinationId'], $identity['sourceId'], $identity['generation']],
        );
    }
}
