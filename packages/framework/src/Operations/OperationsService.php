<?php

declare(strict_types=1);

namespace Mammu\Operations;

use Mammu\Realtime\PresenceService;
use Mammu\Realtime\RealtimeManager;

/**
 * Opt-in administrative operations service with strict authorization, audit logging, and registered-command execution.
 */
final class OperationsService {
    /** @var array<string, callable(array<string, mixed>): array<string, mixed>> */
    private array $registeredCommands = [];

    public function __construct(
        private readonly bool $enabled,
        private readonly OperationsAuthorizer $authorizer,
        private readonly AuditLogInterface $auditLog,
        private readonly ?RealtimeManager $realtime = null,
        private readonly ?PresenceService $presence = null,
    ) {
    }

    /**
     * @param callable(array<string, mixed>): array<string, mixed> $handler
     */
    public function registerCommand(string $name, callable $handler): void {
        $this->registeredCommands[$name] = $handler;
    }

    /**
     * @param array<int, string> $grantedPermissions
     * @return array<string, mixed>
     */
    public function overview(
        ?string $actorId,
        array $grantedPermissions,
        ?string $actorTenantId = null,
        ?string $targetTenantId = null,
    ): array {
        $this->assertAuthorized('operations.overview', $actorId, $grantedPermissions, $actorTenantId, $targetTenantId);

        $realtimeInfo = null;
        if ($this->realtime !== null) {
            $caps = $this->realtime->capabilities();
            $realtimeInfo = [
                'driver' => $this->realtime->transport()->name(),
                'capabilities' => [
                    'publicChannels' => $caps->supportsPublicChannels,
                    'privateChannels' => $caps->supportsPrivateChannels,
                    'multiTopicPublish' => $caps->supportsMultiTopicPublish,
                    'presence' => $caps->supportsPresence,
                    'clientEvents' => $caps->supportsClientEvents,
                    'replay' => $caps->supportsReplay,
                    'nativeWorkerPublish' => $caps->supportsNativeWorkerPublish,
                ],
            ];
        }

        $this->auditLog->record(new AuditEntry(
            actorId: (string) $actorId,
            action: 'operations.overview',
            target: 'system',
            result: 'allowed',
            tenantId: $targetTenantId,
            occurredAt: time(),
        ));

        return [
            'runtime' => [
                'sapi' => PHP_SAPI,
                'phpVersion' => PHP_VERSION,
                'memoryUsageBytes' => memory_get_usage(true),
            ],
            'realtime' => $realtimeInfo,
            'presenceAvailable' => $this->presence !== null,
            'registeredCommands' => array_keys($this->registeredCommands),
        ];
    }

    /**
     * @param array<int, string> $grantedPermissions
     * @param array<string, mixed> $arguments
     * @return array<string, mixed>
     */
    public function executeCommand(
        string $command,
        ?string $actorId,
        array $grantedPermissions,
        array $arguments = [],
        ?string $actorTenantId = null,
        ?string $targetTenantId = null,
        ?string $reason = null,
    ): array {
        $this->assertAuthorized('operations.command.' . $command, $actorId, $grantedPermissions, $actorTenantId, $targetTenantId);

        if (!isset($this->registeredCommands[$command])) {
            $this->auditLog->record(new AuditEntry(
                actorId: (string) $actorId,
                action: 'operations.command.' . $command,
                target: $command,
                result: 'unknown_command',
                tenantId: $targetTenantId,
                reason: $reason,
                occurredAt: time(),
            ));

            throw OperationsException::unknownCommand($command);
        }

        $result = ($this->registeredCommands[$command])($arguments);

        $this->auditLog->record(new AuditEntry(
            actorId: (string) $actorId,
            action: 'operations.command.' . $command,
            target: $command,
            result: 'executed',
            tenantId: $targetTenantId,
            reason: $reason,
            occurredAt: time(),
        ));

        return $result;
    }

    /**
     * @param array<int, string> $grantedPermissions
     */
    private function assertAuthorized(
        string $operation,
        ?string $actorId,
        array $grantedPermissions,
        ?string $actorTenantId,
        ?string $targetTenantId,
    ): void {
        if (!$this->enabled) {
            throw OperationsException::disabled();
        }

        if (!$this->authorizer->isAllowed($actorId, $operation, $grantedPermissions, $actorTenantId, $targetTenantId)) {
            $this->auditLog->record(new AuditEntry(
                actorId: $actorId ?? 'anonymous',
                action: $operation,
                target: $targetTenantId ?? 'system',
                result: 'denied',
                tenantId: $targetTenantId,
                occurredAt: time(),
            ));

            throw OperationsException::unauthorized($operation, $actorId);
        }
    }
}
