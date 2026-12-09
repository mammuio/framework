<?php

declare(strict_types=1);

namespace Mammu\Monitor\Notification;

/**
 * Decides whether a request triggers a notifier alert, based on `when`.
 *
 * Triggers (any one is enough): `statusGte` (int), `statuses` (status list),
 * `exceptions` (any recorded exception, including handled ones), `fatal`,
 * `slowRequest`, `slowQuery`, `slowExternal` (above `slowMs.*`) and
 * `externalErrors` (external call without status or >= 500). With no trigger in
 * `when`, the defaults apply: `statusGte` 500 and `fatal`.
 *
 * Filters (all must pass): `routes` and `ignoreRoutes` (`fnmatch` patterns over
 * the route pattern, e.g. `/v1/payments/*`), `methods` and `environments`.
 */
final class Rules {
    private const TRIGGERS = [
        'statusGte',
        'statuses',
        'exceptions',
        'fatal',
        'slowRequest',
        'slowQuery',
        'slowExternal',
        'externalErrors',
        'executionFailed',
        'executionCancelled',
        'slowCommand',
        'slowJob',
    ];

    /**
     * @param array<string, mixed> $when
     * @param array<string, mixed> $facts see Monitor::notificationFacts()
     */
    public static function matches(array $when, array $facts): bool {
        $kind = $facts['executionKind'] ?? 'http';

        if (!in_array($kind, (array) ($when['executionKinds'] ?? ['http']), true)) {
            return false;
        }

        if ($kind !== 'http') {
            return self::matchesExecution($when, $facts);
        }

        if (!self::passesFilters($when, $facts)) {
            return false;
        }

        if (array_intersect(self::TRIGGERS, array_keys($when)) === []) {
            $when += ['statusGte' => 500, 'fatal' => true];
        }

        $status = (int) $facts['status'];

        if (isset($when['statusGte']) && is_numeric($when['statusGte']) && $status >= (int) $when['statusGte']) {
            return true;
        }

        if (isset($when['statuses'])
            && is_array($when['statuses'])
            && in_array($status, array_map('intval', $when['statuses']), true)) {
            return true;
        }

        $flags = [
            'exceptions' => 'hasException',
            'fatal' => 'hasFatal',
            'slowRequest' => 'slowRequest',
            'slowQuery' => 'slowQuery',
            'slowExternal' => 'slowExternal',
            'externalErrors' => 'hasExternalError',
        ];

        foreach ($flags as $key => $fact) {
            if (!empty($when[$key]) && !empty($facts[$fact])) {
                return true;
            }
        }

        return false;
    }

    /**
     * CLI rules do not interpret HTTP status, method or route.
     *
     * @param array<string, mixed> $when
     * @param array<string, mixed> $facts
     */
    private static function matchesExecution(array $when, array $facts): bool {
        $httpOnly = ['statusGte', 'statuses', 'routes', 'ignoreRoutes', 'methods', 'slowRequest'];

        if (array_intersect($httpOnly, array_keys($when)) !== []) {
            return false;
        }

        $isJob = ($facts['executionKind'] ?? '') === 'job';
        $wrongKind = $isJob
            ? ['commands', 'ignoreCommands', 'slowCommand']
            : ['jobs', 'ignoreJobs', 'slowJob'];

        if (array_intersect($wrongKind, array_keys($when)) !== []) {
            return false;
        }

        $name = (string) ($facts[$isJob ? 'job' : 'command'] ?? '');

        if ($isJob) {
            $when['commands'] = $when['jobs'] ?? [];
            $when['ignoreCommands'] = $when['ignoreJobs'] ?? [];
        }

        if ((!empty($when['commands']) && !self::anyGlob((array) $when['commands'], $name))
            || (!empty($when['ignoreCommands']) && self::anyGlob((array) $when['ignoreCommands'], $name))
            || (!empty($when['environments'])
                && !in_array((string) ($facts['env'] ?? ''), (array) $when['environments'], true))) {
            return false;
        }

        $flags = [
            'executionFailed' => 'executionFailed',
            'executionCancelled' => 'executionCancelled',
            'slowCommand' => 'slowCommand',
            'slowJob' => 'slowJob',
            'exceptions' => 'hasException',
            'fatal' => 'hasFatal',
            'slowQuery' => 'slowQuery',
            'slowExternal' => 'slowExternal',
            'externalErrors' => 'hasExternalError',
        ];

        if (array_intersect(array_keys($flags), array_keys($when)) === []) {
            $when += ['executionFailed' => true, 'fatal' => true];
        }

        foreach ($flags as $trigger => $fact) {
            if (!empty($when[$trigger]) && !empty($facts[$fact])) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, mixed> $when
     * @param array<string, mixed> $facts
     */
    private static function passesFilters(array $when, array $facts): bool {
        $route = (string) ($facts['route'] ?? '');

        if (!empty($when['routes']) && !self::anyGlob((array) $when['routes'], $route)) {
            return false;
        }

        if (!empty($when['ignoreRoutes']) && self::anyGlob((array) $when['ignoreRoutes'], $route)) {
            return false;
        }

        if (!empty($when['methods'])
            && !in_array(
                strtoupper((string) ($facts['method'] ?? '')),
                array_map('strtoupper', array_map('strval', (array) $when['methods'])),
                true,
            )) {
            return false;
        }

        if (!empty($when['environments'])
            && !in_array((string) ($facts['env'] ?? ''), array_map('strval', (array) $when['environments']), true)) {
            return false;
        }

        return true;
    }

    /**
     * @param list<mixed> $patterns
     */
    private static function anyGlob(array $patterns, string $route): bool {
        foreach ($patterns as $pattern) {
            if (is_string($pattern) && fnmatch($pattern, $route)) {
                return true;
            }
        }

        return false;
    }
}
