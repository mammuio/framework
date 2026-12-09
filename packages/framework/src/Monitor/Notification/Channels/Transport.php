<?php

declare(strict_types=1);

namespace Mammu\Monitor\Notification\Channels;

/**
 * HTTP delivery for the webhook channels.
 *
 * Uses raw cURL (not `Mammu\Http\Request`) so the alert is not counted as an
 * external call of the application.
 */
final class Transport {
    /**
     * @param list<string> $headers `Name: value` lines
     * @return int|null HTTP status; null on transport failure
     */
    public static function post(string $url, string $body, array $headers, int $timeoutSeconds): ?int {
        if (!function_exists('curl_init') || preg_match('#^https?://#i', $url) !== 1) {
            return null;
        }

        $curl = curl_init($url);
        curl_setopt_array($curl, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => max(1, min(5, $timeoutSeconds)),
            CURLOPT_TIMEOUT => max(1, $timeoutSeconds),
        ]);

        $ok = curl_exec($curl);
        $status = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);

        return $ok === false || $status === 0 ? null : $status;
    }
}
