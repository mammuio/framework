<?php

declare(strict_types=1);

use Mammu\Http\RequestResult;
use Mammu\Support\Apis;
use Tests\Fixtures\Http\FakeHttpTransport;

/**
 * @param array<string, array{status: int, body: mixed}> $routes
 */
function apisTransport(array $routes): FakeHttpTransport {
    return new FakeHttpTransport(
        static function (string $method, string $url) use ($routes): RequestResult {
            $route = $routes[$url] ?? ['status' => 404, 'body' => ['message' => 'Not found']];

            return new RequestResult(
                $route['status'],
                'application/json',
                0.01,
                json_encode($route['body'], JSON_THROW_ON_ERROR),
            );
        },
    );
}

it('fetches holidays by year', function (): void {
    $transport = apisTransport([
        'https://brasilapi.com.br/api/feriados/v1/2026' => [
            'status' => 200,
            'body' => [['date' => '2026-01-01', 'name' => 'Confraternização mundial']],
        ],
    ]);
    $apis = new Apis($transport);

    expect($apis->brasilApiHolidays(2026))->toHaveCount(1)
        ->and($transport->calls[0]['url'])->toBe('https://brasilapi.com.br/api/feriados/v1/2026')
        ->and($apis->brasilApiHolidays('invalid'))->toBeFalse()
        ->and($apis->BrasilApiHolidays(2026))->toHaveCount(1);
});

it('finds companies by CNPJ and strips punctuation', function (): void {
    $transport = apisTransport([
        'https://brasilapi.com.br/api/cnpj/v1/12345678000190' => [
            'status' => 200,
            'body' => ['cnpj' => '12345678000190', 'razao_social' => 'Example Ltda'],
        ],
    ]);
    $apis = new Apis($transport);

    expect($apis->brasilApiFindCnpj('12.345.678/0001-90'))->toMatchArray([
        'cnpj' => '12345678000190',
        'razao_social' => 'Example Ltda',
    ])->and($apis->brasilApiFindCnpj('---'))->toBeFalse()
        ->and($transport->calls)->toHaveCount(1);
});

it('finds addresses by CEP and maps coordinates', function (): void {
    $transport = apisTransport([
        'https://brasilapi.com.br/api/cep/v2/01001000' => [
            'status' => 200,
            'body' => [
                'cep' => '01001000',
                'state' => 'SP',
                'city' => 'São Paulo',
                'neighborhood' => 'Sé',
                'street' => 'Praça da Sé',
                'location' => ['coordinates' => ['latitude' => -23.55, 'longitude' => -46.63]],
            ],
        ],
    ]);
    $apis = new Apis($transport);

    expect($apis->brasilApiFindCep('01001-000'))->toBe([
        'cep' => '01001000',
        'state' => 'SP',
        'city' => 'São Paulo',
        'neighborhood' => 'Sé',
        'street' => 'Praça da Sé',
        'location' => ['lat' => -23.55, 'lng' => -46.63],
    ])->and($apis->brasilApiFindCep(''))->toBeFalse();
});

it('lists banks and fetches a bank by code', function (): void {
    $transport = apisTransport([
        'https://brasilapi.com.br/api/banks/v1' => [
            'status' => 200,
            'body' => [['code' => 1, 'name' => 'Banco do Brasil']],
        ],
        'https://brasilapi.com.br/api/banks/v1/001' => [
            'status' => 200,
            'body' => ['code' => 1, 'name' => 'Banco do Brasil'],
        ],
    ]);
    $apis = new Apis($transport);

    expect($apis->brasilApiBanks())->toHaveCount(1)
        ->and($apis->brasilApiBanks('001'))->toMatchArray(['name' => 'Banco do Brasil'])
        ->and($apis->brasilApiBanks('abc'))->toBeFalse()
        ->and($transport->calls)->toHaveCount(2);
});

it('lists taxes and fetches a tax by name', function (): void {
    $transport = apisTransport([
        'https://brasilapi.com.br/api/taxas/v1' => [
            'status' => 200,
            'body' => [['nome' => 'Selic', 'valor' => 10.5]],
        ],
        'https://brasilapi.com.br/api/taxas/v1/selic' => [
            'status' => 200,
            'body' => ['nome' => 'Selic', 'valor' => 10.5],
        ],
    ]);
    $apis = new Apis($transport);

    expect($apis->brasilApiTax())->toHaveCount(1)
        ->and($apis->brasilApiTax('selic'))->toMatchArray(['valor' => 10.5])
        ->and($transport->calls)->toHaveCount(2);
});

it('returns false for non-200 responses and transport failures', function (): void {
    $notFound = apisTransport([]);
    $offline = new FakeHttpTransport(
        static fn (): RequestResult => throw new RuntimeException('offline'),
    );

    expect((new Apis($notFound))->brasilApiHolidays(2026))->toBeFalse()
        ->and((new Apis($offline))->brasilApiBanks())->toBeFalse();
});
