<?php

declare(strict_types=1);

namespace Mammu\Http;

use RuntimeException;

/**
 * cURL-backed transport. The cURL extension is required only when this transport is used.
 */
final class CurlTransport implements HttpTransportInterface {
    public function send(
        string $method,
        string $url,
        array|string|null $body,
        array $headers,
        int $timeout,
        int $connectTimeout,
    ): RequestResult {
        if (!function_exists('curl_init')) {
            throw new RuntimeException('The cURL extension is required for outbound HTTP requests.');
        }

        $curl = curl_init();
        if ($curl === false) {
            throw new RuntimeException('Unable to initialize a cURL handle.');
        }

        $options = [
            CURLOPT_CUSTOMREQUEST => strtoupper($method),
            CURLOPT_URL => $url,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_CONNECTTIMEOUT => max(0, $connectTimeout),
            CURLOPT_TIMEOUT => max(0, $timeout),
        ];

        if ($body !== null) {
            $options[CURLOPT_POSTFIELDS] = $body;
        }

        if ($headers !== []) {
            $headerLines = [];
            foreach ($headers as $name => $value) {
                $headerLines[] = $name . ': ' . $value;
            }
            $options[CURLOPT_HTTPHEADER] = $headerLines;
        }

        try {
            curl_setopt_array($curl, $options);

            $raw = curl_exec($curl);
            if ($raw === false) {
                throw new RuntimeException(sprintf(
                    'HTTP request failed (code %d): %s',
                    curl_errno($curl),
                    curl_error($curl),
                ));
            }

            $code = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
            $contentType = curl_getinfo($curl, CURLINFO_CONTENT_TYPE);
            $timing = curl_getinfo($curl, CURLINFO_TOTAL_TIME);

            return new RequestResult(
                $code,
                is_string($contentType) && $contentType !== '' ? $contentType : null,
                (float) $timing,
                is_string($raw) ? $raw : '',
            );
        } finally {
            curl_close($curl);
        }
    }
}
