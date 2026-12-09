<?php

declare(strict_types=1);

use Mammu\Enum\Protocol;
use Mammu\Foundation\ConfigRepository;
use Mammu\Support\Email;

it('reports missing SMTP configuration without throwing', function (): void {
    $email = new Email();
    expect($email->getError())->toContain('missing');

    $result = $email->send(['Sender', 'from@example.test'], ['User', 'to@example.test'], 'Hi', ['html' => '<p>Hi</p>']);
    expect($result)->toBeString();
    expect($email->getError())->toBe($result);
});

it('builds from ConfigRepository and sends via injectable sender', function (): void {
    $captured = null;
    $config = new ConfigRepository([
        'smtp' => [
            'hostname' => 'smtp.example.test',
            'user' => 'mailer',
            'password' => 'secret',
            'port' => 587,
        ],
    ]);

    $email = Email::fromConfig(
        $config,
        null,
        static function (array $server, array $from, array $to, string $subject, array $content, array $attachs) use (&$captured): bool {
            $captured = compact('server', 'from', 'to', 'subject', 'content', 'attachs');

            return true;
        },
    );

    $result = $email->send(
        ['Mammu', 'no-reply@example.test'],
        ['Alice', 'alice@example.test'],
        'Welcome',
        ['html' => '<p>Hello</p>', 'alt' => 'Hello'],
        ['/tmp/doc.pdf'],
    );

    expect($result)->toBeTrue();
    expect($email->getError())->toBeNull();
    expect($captured['server']['hostname'])->toBe('smtp.example.test');
    expect($captured['to'])->toBe(['Alice', 'alice@example.test']);
    expect($captured['subject'])->toBe('Welcome');
    expect($captured['attachs'])->toBe(['/tmp/doc.pdf']);
});

it('supports define() with Protocol enum and captures sender exceptions', function (): void {
    $email = Email::define(
        Protocol::Smtp,
        ['host' => 'smtp.example.test'],
        ['ssl' => ['verify_peer' => true]],
        false,
        null,
        static function (): bool {
            throw new RuntimeException('SMTP auth failed');
        },
    );

    expect($email->protocol())->toBe(Protocol::Smtp);

    $result = $email->send(['A', 'a@test'], ['B', 'b@test'], 'Subj', ['html' => 'x']);
    expect($result)->toBe('SMTP auth failed');
    expect($email->getError())->toBe('SMTP auth failed');
});
