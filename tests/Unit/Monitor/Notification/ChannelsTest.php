<?php

declare(strict_types=1);

use Mammu\Monitor\Notification\Channels\DiscordNotifier;
use Mammu\Monitor\Notification\Channels\EmailNotifier;
use Mammu\Monitor\Notification\Channels\SlackNotifier;
use Mammu\Monitor\Notification\Channels\TeamsNotifier;
use Mammu\Monitor\Notification\Channels\Transport;
use Mammu\Monitor\Notification\Channels\WebhookNotifier;
use Mammu\Monitor\Notification\Notification;

function sampleNotification(string $message = 'Database connection lost'): Notification {
    return new Notification(
        reasons: ['exception'],
        requestId: 'req-999',
        route: '/api/health',
        method: 'GET',
        status: 500,
        durationMs: 125.4,
        env: 'test',
        release: '1.0.0',
        userId: null,
        exceptions: [[
            'class' => 'RuntimeException',
            'message' => $message,
            'file' => 'app.php',
            'line' => 10,
            'traceHash' => 'abc123',
            'fatal' => false,
        ]],
        externalErrors: [],
        fingerprint: 'fp-db',
        occurredAt: new DateTimeImmutable('2026-12-07T22:00:00Z'),
    );
}

it('validates webhookUrl and hides it on transport or non-2xx failures', function (): void {
    $missingUrl = new WebhookNotifier([], static fn (): ?int => 200);
    expect(fn () => $missingUrl->notify(sampleNotification()))
        ->toThrow(InvalidArgumentException::class, 'missing webhookUrl');

    $secretUrl = 'https://hooks.example.test/super-secret-token';
    $noResponse = new WebhookNotifier(['webhookUrl' => $secretUrl], static fn (): ?int => null);

    try {
        $noResponse->notify(sampleNotification());
        expect()->fail('Expected RuntimeException');
    } catch (RuntimeException $e) {
        expect($e->getMessage())->toContain('no response');
        expect($e->getMessage())->not->toContain('super-secret-token');
    }

    $badStatus = new WebhookNotifier(['webhookUrl' => $secretUrl], static fn (): ?int => 502);

    try {
        $badStatus->notify(sampleNotification());
        expect()->fail('Expected RuntimeException');
    } catch (RuntimeException $e) {
        expect($e->getMessage())->toContain('502');
        expect($e->getMessage())->not->toContain('super-secret-token');
    }
});

it('sends signed JSON payload and sanitized headers in WebhookNotifier', function (): void {
    $captured = null;
    $notifier = new WebhookNotifier(
        [
            'webhookUrl' => 'https://hooks.example.test/webhook',
            'secret' => 'top-secret',
            'timeoutSeconds' => 7,
            'headers' => [
                'X-Trace' => "abc\r\ndef",
            ],
        ],
        static function (string $url, string $body, array $headers, int $timeout) use (&$captured): ?int {
            $captured = compact('url', 'body', 'headers', 'timeout');

            return 204;
        },
    );

    $notification = sampleNotification();
    $notifier->notify($notification);

    expect($captured)->not->toBeNull();
    expect($captured['url'])->toBe('https://hooks.example.test/webhook');
    expect($captured['timeout'])->toBe(7);
    expect(json_decode($captured['body'], true))->toBe($notification->toArray());
    expect($captured['headers'])->toContain('Content-Type: application/json');
    expect($captured['headers'])->toContain('X-Trace: abcdef');
    expect($captured['headers'])->toContain(
        'X-Mammu-Signature: sha256=' . hash_hmac('sha256', $captured['body'], 'top-secret'),
    );
});

it('formats Slack, Discord, and Teams payloads via injectable transport', function (): void {
    $slackBody = null;
    $slack = new SlackNotifier(
        [
            'webhookUrl' => 'https://hooks.slack.test/services/a/b/c',
            'mention' => '<!here>',
            'username' => 'MammuBot',
            'channel' => '#alerts',
        ],
        static function (string $url, string $body) use (&$slackBody): ?int {
            $slackBody = json_decode($body, true);

            return 200;
        },
    );
    $slack->notify(sampleNotification());
    expect($slackBody['text'])->toStartWith('<!here> :rotating_light: ');
    expect($slackBody['username'])->toBe('MammuBot');
    expect($slackBody['channel'])->toBe('#alerts');

    $discordBody = null;
    $discord = new DiscordNotifier(
        ['webhookUrl' => 'https://discord.test/api/webhooks/1/2'],
        static function (string $url, string $body) use (&$discordBody): ?int {
            $discordBody = json_decode($body, true);

            return 200;
        },
    );
    $discord->notify(sampleNotification(str_repeat('x', 2500)));
    expect(mb_strlen($discordBody['content']))->toBeLessThanOrEqual(2000);

    $teamsBody = null;
    $teams = new TeamsNotifier(
        ['webhookUrl' => 'https://outlook.office.test/webhook/1'],
        static function (string $url, string $body) use (&$teamsBody): ?int {
            $teamsBody = json_decode($body, true);

            return 200;
        },
    );
    $teams->notify(sampleNotification());
    expect($teamsBody['@type'])->toBe('MessageCard');
    expect($teamsBody['themeColor'])->toBe('D13438');
    expect($teamsBody['title'])->toContain('500');
});

it('rejects non-http URLs in Transport without network calls', function (): void {
    expect(Transport::post('file:///etc/passwd', '{}', [], 1))->toBeNull();
    expect(Transport::post('ftp://example.test/hook', '{}', [], 1))->toBeNull();
});

it('delivers alerts via EmailNotifier and reports partial recipient failures', function (): void {
    $missingTo = new EmailNotifier([], static fn (): bool => true);
    expect(fn () => $missingTo->notify(sampleNotification()))
        ->toThrow(InvalidArgumentException::class, 'missing to');

    $sentTo = [];
    $notifier = new EmailNotifier(
        [
            'to' => ['ops@example.test', ['OnCall', 'oncall@example.test']],
            'from' => ['AlertBot', 'alerts@example.test'],
            'subjectPrefix' => '[PROD] ',
        ],
        static function (array $from, array $to, string $subject, array $content) use (&$sentTo): string|bool {
            $sentTo[] = compact('from', 'to', 'subject', 'content');

            return $to[1] === 'ops@example.test' ? true : 'SMTP error';
        },
    );

    expect(fn () => $notifier->notify(sampleNotification()))
        ->toThrow(RuntimeException::class, '1 of 2 delivery(ies) failed');

    expect($sentTo)->toHaveCount(2);
    expect($sentTo[0]['from'])->toBe(['AlertBot', 'alerts@example.test']);
    expect($sentTo[0]['subject'])->toStartWith('[PROD] ');
    expect($sentTo[1]['to'])->toBe(['OnCall', 'oncall@example.test']);
});
