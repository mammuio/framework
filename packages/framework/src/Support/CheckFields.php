<?php

declare(strict_types=1);

namespace Mammu\Support;

use Mammu\Http\Http;

/**
 * Validates request field definitions and raises a controlled 400 response on failure.
 */
final class CheckFields {
    /**
     * @param array<string, mixed> $fields
     */
    public static function check(array $fields): bool {
        $errors = [];

        foreach ($fields as $key => $item) {
            $field = (string) $key;
            $definition = is_array($item) ? $item : ['content' => $item];

            if (($definition['isBoolean'] ?? false) === true) {
                $content = $definition['content'] ?? null;
                if ($content !== false && $content !== true && $content !== 'false' && $content !== 'true') {
                    $errors[] = self::error($field, 'must be boolean (true/false)');
                }

                continue;
            }

            $content = $definition['content'] ?? null;
            if ($content === null || $content === '' || $content === []) {
                $errors[] = self::error($field, 'was not provided or is null');

                continue;
            }

            foreach (self::specialCheckErrors($field, $definition, $content) as $error) {
                $errors[] = $error;
            }

            $acceptError = self::acceptError($field, $definition);
            if ($acceptError !== null) {
                $errors[] = $acceptError;
            }
        }

        if ($errors !== []) {
            Http::response('Error validating protected items in request', $errors, 400);
        }

        return true;
    }

    /**
     * Validates `required` fields declared in `#[Router(docs: ['fields' => [...]])]`.
     * URL components are ignored because route matching already guarantees them.
     *
     * @param list<array<string, mixed>> $fields
     * @param array<string, mixed> $data
     */
    public static function checkFromDocsFields(array $fields, array $data): void {
        $input = [];

        foreach ($fields as $field) {
            if (empty($field['required']) || ($field['location'] ?? null) === 'urlcomponent') {
                continue;
            }

            $name = $field['name'] ?? null;
            if (!is_string($name) || $name === '') {
                continue;
            }

            $entry = ['content' => $data[$name] ?? null];
            foreach (['specialCheck', 'accept', 'caseSensitive', 'isBoolean', 'fields'] as $option) {
                if (array_key_exists($option, $field)) {
                    $entry[$option] = $field[$option];
                }
            }

            if (($field['type'] ?? null) === 'boolean') {
                $entry['isBoolean'] = true;
            }

            $input[$name] = $entry;
        }

        if ($input !== []) {
            self::check($input);
        }
    }

    /**
     * @param array<string, mixed> $definition
     * @return list<array{field: string, msg: string}>
     */
    private static function specialCheckErrors(string $field, array $definition, mixed $content): array {
        $special = $definition['specialCheck'] ?? null;
        if (!is_string($special) || $special === '') {
            return [];
        }

        return match ($special) {
            'email' => Valid::email($content) === false
                ? [self::error($field, 'must contain a valid e-mail address')]
                : [],
            'cpf' => Valid::cpf($content)
                ? []
                : [self::error($field, 'must contain a valid CPF')],
            'cnpj' => Valid::cnpj($content)
                ? []
                : [self::error($field, 'must contain a valid CNPJ')],
            'date' => Valid::date($content)
                ? []
                : [self::error($field, 'must contain a valid date')],
            'isArray' => is_array($content)
                ? []
                : [self::error($field, 'expects an array of data')],
            'array' => self::arrayFieldErrors($field, $definition, $content),
            default => [],
        };
    }

    /**
     * @param array<string, mixed> $definition
     * @return list<array{field: string, msg: string}>
     */
    private static function arrayFieldErrors(string $field, array $definition, mixed $content): array {
        $nestedFields = $definition['fields'] ?? null;
        if (!is_array($content) || !is_array($nestedFields)) {
            return [self::error($field, 'expects an array of data')];
        }

        $errors = [];

        foreach ($nestedFields as $nested) {
            $nestedKey = (string) $nested;
            if (empty($content[$nestedKey])) {
                $errors[] = [
                    'field' => $field,
                    'msg' => sprintf("The field '%s'->'%s' must be filled", $field, $nestedKey),
                ];
            }
        }

        return $errors;
    }

    /**
     * @param array<string, mixed> $definition
     * @return array{field: string, msg: string}|null
     */
    private static function acceptError(string $field, array $definition): ?array {
        $accepted = $definition['accept'] ?? null;
        if (!is_array($accepted) || $accepted === []) {
            return null;
        }

        $caseSensitive = !(isset($definition['caseSensitive']) && $definition['caseSensitive'] === false);
        $content = $definition['content'] ?? null;
        $isAcceptable = false;

        foreach ($accepted as $candidate) {
            if (is_string($content) && is_string($candidate) && !$caseSensitive) {
                if (strtolower($candidate) === strtolower($content)) {
                    $isAcceptable = true;

                    break;
                }

                continue;
            }

            if ($candidate == $content) {
                $isAcceptable = true;

                break;
            }
        }

        return $isAcceptable
            ? null
            : self::error($field, 'does not contain a value accepted by this API');
    }

    /**
     * @return array{field: string, msg: string}
     */
    private static function error(string $field, string $reason): array {
        return [
            'field' => $field,
            'msg' => sprintf("The field '%s' %s", $field, $reason),
        ];
    }
}
