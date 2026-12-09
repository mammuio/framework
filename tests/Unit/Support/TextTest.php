<?php

declare(strict_types=1);

use Mammu\Support\Text;

it('normalizes names with preposition-aware capitalization', function (): void {
    expect(Text::capitalizeName('joão da silva'))->toBe('João da Silva')
        ->and(Text::capitalizeName('MARIA DOS SANTOS'))->toBe('Maria dos Santos')
        ->and(Text::capitalizeName(''))->toBe('');
});

it('reduces long names while keeping first and last names', function (): void {
    expect(Text::reduceName('João Carlos da Silva', 12))->toBe('João C. Silva')
        ->and(Text::reduceName('Ana', 20))->toBe('Ana');
});

it('limits text on word boundaries and slugifies strings', function (): void {
    expect(Text::limit('hello world foo', 11))->toBe('hello...')
        ->and(Text::limit('short', 20))->toBe('short')
        ->and(Text::slugify('Olá Mundo / Teste'))->toBe('ola-mundo-teste')
        ->and(Text::slugify('  Multiple   spaces  '))->toBe('-multiple-spaces-');
});

it('removes accents while preserving case', function (): void {
    expect(Text::accentClear('João Ação Coração'))->toBe('Joao Acao Coracao')
        ->and(Text::accentClear('ÁÉÍÓÚÇ'))->toBe('AEIOUC');
});
