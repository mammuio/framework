<?php

declare(strict_types=1);

namespace Mammu\Monitor\Api;

use DateTimeImmutable;
use DateTimeZone;
use Mammu\Monitor\Config;
use Mammu\Monitor\Reader;
use Mammu\Support\ConfigKeys;
use Throwable;

/**
 * Optional JSON read service for the monitor.
 *
 * It registers no routes: the project writes its own controller methods (with
 * `middlewares: ['authentication']`) and delegates here, so authentication and
 * authorization stay with the project. Off by default
 * (`settings.monitor.api.enabled`). It never throws: always returns the
 * controller format `[message, data, HTTP status]`.
 */
final class MonitorApi {
    private const ENDPOINTS = [
        'routes',
        'queries',
        'exceptions',
        'external',
        'throughput',
        'request',
        'commands',
        'jobs',
        'execution',
    ];
    private const ORDERS = ['sumMs', 'hits', 'errors', 'maxMs', 'avgMs'];
    private const DEFAULT_LIMIT = 20;
    private const MAX_LIMIT = 1000;

    private ?Reader $reader;

    public function __construct(
        private readonly Config $config,
        ?Reader $reader = null,
    ) {
        $this->reader = $reader;
    }

    /**
     * @param array<mixed> $params query-string parameters (any type; validated here)
     * @return array{0: string, 1: array<mixed>, 2: int}
     */
    public function handle(string $endpoint, array $params): array {
        try {
            // Before any database access.
            if ($this->config->get('api.enabled') !== true) {
                return ['Monitor API disabled', [], 404];
            }

            if (!in_array($endpoint, self::ENDPOINTS, true)) {
                return ['Unknown endpoint', [], 404];
            }

            return $this->dispatch($endpoint, $params);
        } catch (Throwable $e) {
            // Never leak the message (it may contain a DSN, host or user): only the class goes to the log.
            error_log('[Mammu][monitor] MonitorApi failed with ' . get_class($e));

            return ['Error querying the monitor', [], 500];
        }
    }

    /**
     * @param array<mixed> $params
     * @return array{0: string, 1: array<mixed>, 2: int}
     */
    private function dispatch(string $endpoint, array $params): array {
        if ($endpoint === 'execution') {
            $id = $params['id'] ?? null;

            if (!is_string($id) || preg_match('/\A[a-f0-9]{32}\z/', $id) !== 1) {
                return ['Invalid id parameter', [], 422];
            }

            $detail = $this->reader()->execution($id);

            return $detail === null ? ['Execution not found', [], 404] : ['', $detail, 200];
        }

        if ($endpoint === 'request') {
            $id = $params['id'] ?? null;

            if (!is_string($id) || preg_match('/^[A-Za-z0-9-]{8,64}\z/D', $id) !== 1) {
                return ['Invalid id parameter', [], 422];
            }

            $detail = $this->reader()->request($id);

            return $detail === null ? ['Request not found', [], 404] : ['', $detail, 200];
        }

        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $to = array_key_exists('to', $params) ? $this->parseDate($params['to']) : $now;

        if ($to === null) {
            return ['Invalid to parameter', [], 422];
        }

        $from = array_key_exists('from', $params)
            ? $this->parseDate($params['from'])
            : $to->modify('-24 hours');

        if ($from === null) {
            return ['Invalid from parameter', [], 422];
        }

        if ($from >= $to) {
            return ['Invalid range: from must be before to', [], 422];
        }

        if ($endpoint === 'throughput') {
            return ['', $this->reader()->throughput($from, $to), 200];
        }

        $limit = array_key_exists('limit', $params) ? $this->parseLimit($params['limit']) : self::DEFAULT_LIMIT;

        if ($limit === null) {
            return ['Invalid limit parameter', [], 422];
        }

        if (in_array($endpoint, ['routes', 'external', 'commands', 'jobs'], true)) {
            $order = 'sumMs';
            // `orderBy` (camelCase) wins over the legacy `order_by` alias; the
            // value accepts `sumMs` or `sum_ms`.
            $orderKey = array_key_exists('orderBy', $params)
                ? 'orderBy'
                : (array_key_exists('order_by', $params) ? 'order_by' : null);

            if ($orderKey !== null) {
                $order = is_string($params[$orderKey]) ? ConfigKeys::camelKey($params[$orderKey]) : null;

                if ($order === null || !in_array($order, self::ORDERS, true)) {
                    return ['Invalid orderBy parameter', [], 422];
                }
            }

            $data = match ($endpoint) {
                'routes' => $this->reader()->routes($from, $to, $limit, $order),
                'external' => $this->reader()->external($from, $to, $limit, $order),
                'commands' => $this->reader()->commands($from, $to, $limit, $order),
                'jobs' => $this->reader()->jobs($from, $to, $limit, $order),
            };

            return ['', $data, 200];
        }

        $data = $endpoint === 'queries'
            ? $this->reader()->slowQueries($from, $to, $limit)
            : $this->reader()->exceptions($from, $to, $limit);

        return ['', $data, 200];
    }

    private function reader(): Reader {
        return $this->reader ??= new Reader($this->config);
    }

    /** Integer (or digits-only string) between 1 and 1000; otherwise null. */
    private function parseLimit(mixed $value): ?int {
        if (is_string($value) && preg_match('/^[0-9]{1,4}\z/D', $value) === 1) {
            $value = (int) $value;
        }

        if (!is_int($value) || $value < 1 || $value > self::MAX_LIMIT) {
            return null;
        }

        return $value;
    }

    /**
     * ISO-8601 (with `T` or a space; optional `Z`, `±HH:MM` or `±HHMM`) or
     * `Y-m-d H:i:s` (UTC). No free text: strict format, no date overflow.
     */
    private function parseDate(mixed $value): ?DateTimeImmutable {
        if (!is_string($value)) {
            return null;
        }

        $pattern = '/^(\d{4}-\d{2}-\d{2})[T ](\d{2}:\d{2}:\d{2})(?:\.\d{1,6})?(Z|[+-]\d{2}:?\d{2})?\z/D';

        if (preg_match($pattern, $value, $matches) !== 1) {
            return null;
        }

        $zone = 'UTC';

        if (isset($matches[3]) && $matches[3] !== 'Z') {
            $sign = $matches[3][0];
            $hours = (int) substr($matches[3], 1, 2);
            $minutes = (int) substr(str_replace(':', '', $matches[3]), 3, 2);

            if ($hours > 14 || $minutes > 59) {
                return null;
            }

            $zone = sprintf('%s%02d:%02d', $sign, $hours, $minutes);
        }

        $date = DateTimeImmutable::createFromFormat(
            '!Y-m-d H:i:s',
            $matches[1] . ' ' . $matches[2],
            new DateTimeZone($zone),
        );
        $errors = DateTimeImmutable::getLastErrors();

        if ($date === false || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))) {
            return null;
        }

        return $date->setTimezone(new DateTimeZone('UTC'));
    }
}
