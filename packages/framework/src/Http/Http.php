<?php

declare(strict_types=1);

namespace Mammu\Http;

use Mammu\Enum\HttpBodyEncoded;
use Mammu\Enum\HttpMethod;
use Mammu\Enum\HttpStatusCode;

final class Http {
    /**
     * @deprecated Use Request::get()/post()/put()/delete() instead.
     *
     * @param array<string, mixed>|string $body
     * @param array<string, scalar> $headers
     * @return array{code: int, response: mixed}
     */
    public static function request(
        string|HttpMethod $method,
        string $url,
        array|string $body = [],
        array $headers = [],
        int $timeout = Request::DEFAULT_TIMEOUT,
        int $connectTimeout = Request::DEFAULT_CONNECT_TIMEOUT,
    ): array {
        $request = Request::create($method)->url($url)->headers($headers)->timeout($timeout, $connectTimeout);

        $methodName = $method instanceof HttpMethod ? $method->name : strtoupper(trim($method));
        if ($body !== [] && $body !== '') {
            $request->body($body, $methodName === 'GET' ? HttpBodyEncoded::URLEncoded : null);
        }

        $result = $request->send();

        return ['code' => $result->code, 'response' => $result->body];
    }

    /**
     * Terminates the current request flow with a JSON response via HttpResponseException.
     *
     * @param array<string, string|list<string>> $headers
     */
    public static function response(
        string $message = '',
        mixed $data = [],
        int|HttpStatusCode $status = 200,
        array $headers = [],
    ): never {
        $statusCode = $status instanceof HttpStatusCode ? $status->value : $status;
        if ($statusCode < 100 || $statusCode > 599) {
            $statusCode = 500;
        }

        $payload = [];
        if ($message !== '') {
            $payload['message'] = $message;
        }
        if ($data !== [] && $data !== null) {
            $payload['data'] = $data;
        }

        throw new HttpResponseException($payload, $statusCode, Response::json($payload, $statusCode, $headers));
    }

    public static function send(Response $response): never {
        throw new HttpResponseException([], $response->status, $response);
    }

    public static function requireBasicAuth(
        string $username,
        string $password,
        string $realm = 'Restricted',
    ): void {
        $authUser = $_SERVER['PHP_AUTH_USER'] ?? null;
        $authPass = $_SERVER['PHP_AUTH_PW'] ?? null;

        if ($authUser === null) {
            $header = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? null;
            if (is_string($header) && str_starts_with($header, 'Basic ')) {
                $decoded = base64_decode(substr($header, 6), true);
                if (is_string($decoded)) {
                    [$authUser, $authPass] = array_pad(explode(':', $decoded, 2), 2, null);
                }
            }
        }

        if (!hash_equals($username, (string) $authUser) || !hash_equals($password, (string) $authPass)) {
            self::send(new Response('Unauthorized.', 401, ['WWW-Authenticate' => 'Basic realm="' . $realm . '"']));
        }
    }
}
