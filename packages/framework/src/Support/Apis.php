<?php

declare(strict_types=1);

namespace Mammu\Support;

use Mammu\Http\CurlTransport;
use Mammu\Http\HttpTransportInterface;
use Mammu\Http\Request;
use RuntimeException;

/**
 * BrasilAPI client. Method names are camelCase; legacy PascalCase calls keep working because PHP method names
 * are case-insensitive.
 */
final class Apis {
    public const BASE_URL = 'https://brasilapi.com.br/api';

    public function __construct(
        private readonly HttpTransportInterface $transport = new CurlTransport(),
        private readonly string $baseUrl = self::BASE_URL,
    ) {
    }

    /**
     * @return array<mixed>|false
     */
    public function brasilApiHolidays(int|string $year): array|false {
        if (!is_numeric($year) || (int) $year <= 0) {
            return false;
        }

        return $this->get('/feriados/v1/' . (int) $year);
    }

    /**
     * @return array<mixed>|false
     */
    public function brasilApiFindCnpj(string $cnpj): array|false {
        $cnpj = preg_replace('/[^0-9]/', '', $cnpj) ?? '';
        if ($cnpj === '') {
            return false;
        }

        return $this->get('/cnpj/v1/' . $cnpj);
    }

    /**
     * @return array<string, mixed>|false
     */
    public function brasilApiFindCep(string $cep): array|false {
        $cep = preg_replace('/[^0-9]/', '', $cep) ?? '';
        if ($cep === '') {
            return false;
        }

        $response = $this->get('/cep/v2/' . $cep);
        if ($response === false) {
            return false;
        }

        $location = is_array($response['location'] ?? null) ? $response['location'] : [];
        $coordinates = is_array($location['coordinates'] ?? null) ? $location['coordinates'] : [];

        return [
            'cep' => $response['cep'] ?? null,
            'state' => $response['state'] ?? null,
            'city' => $response['city'] ?? null,
            'neighborhood' => $response['neighborhood'] ?? null,
            'street' => $response['street'] ?? null,
            'location' => [
                'lat' => $coordinates['latitude'] ?? null,
                'lng' => $coordinates['longitude'] ?? null,
            ],
        ];
    }

    /**
     * @return array<mixed>|false
     */
    public function brasilApiBanks(int|string|null $bank = null): array|false {
        if ($bank === null || $bank === '') {
            return $this->get('/banks/v1');
        }

        $code = preg_replace('/[^0-9]/', '', (string) $bank) ?? '';
        if ($code === '') {
            return false;
        }

        return $this->get('/banks/v1/' . $code);
    }

    /**
     * @return array<mixed>|false
     */
    public function brasilApiTax(string|int|null $tax = null): array|false {
        if ($tax === null || $tax === '') {
            return $this->get('/taxas/v1');
        }

        return $this->get('/taxas/v1/' . rawurlencode((string) $tax));
    }

    /**
     * @return array<mixed>|false
     */
    private function get(string $path): array|false {
        try {
            $result = (new Request($this->transport))
                ->method('GET')
                ->url(rtrim($this->baseUrl, '/') . $path)
                ->send();
        } catch (RuntimeException) {
            return false;
        }

        if ($result->code !== 200) {
            return false;
        }

        return is_array($result->body) ? $result->body : false;
    }
}
