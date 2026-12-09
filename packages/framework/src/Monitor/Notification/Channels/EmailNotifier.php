<?php

declare(strict_types=1);

namespace Mammu\Monitor\Notification\Channels;

use Closure;
use InvalidArgumentException;
use Mammu\Monitor\Notification\Notification;
use Mammu\Monitor\Notification\NotifierInterface;
use Mammu\Support\Email;
use RuntimeException;

/**
 * Email alert channel via `Mammu\Support\Email`.
 *
 * Options: `to` (list of emails or `[name, email]` pairs), `from` (`[name, email]`),
 * `subjectPrefix`, and `smtp` (server config array). Sends one email per recipient;
 * if any fails, the remaining recipients are still attempted and a final
 * `RuntimeException` reports how many failed.
 */
final class EmailNotifier implements NotifierInterface {
    /** @var Closure(array{0: string, 1: string}, array{0: string, 1: string}, string, array<string, mixed>): (string|bool) */
    private Closure $sender;

    /**
     * @param array<string, mixed> $options
     * @param callable(array{0: string, 1: string}, array{0: string, 1: string}, string, array<string, mixed>): (string|bool)|null $sender
     */
    public function __construct(
        private readonly array $options = [],
        ?callable $sender = null,
    ) {
        $this->sender = $sender !== null
            ? Closure::fromCallable($sender)
            : function (array $from, array $to, string $subject, array $content): string|bool {
                $server = $this->options['smtp'] ?? [];

                return (new Email(is_array($server) ? $server : []))->send($from, $to, $subject, $content);
            };
    }

    public function notify(Notification $notification): void {
        $recipients = (array) ($this->options['to'] ?? []);

        if ($recipients === []) {
            throw new InvalidArgumentException('EmailNotifier: missing to option.');
        }

        $rawFrom = (array) ($this->options['from'] ?? ['Mammu Monitor', 'monitor@localhost']);
        $from = [(string) ($rawFrom[0] ?? 'Mammu Monitor'), (string) ($rawFrom[1] ?? 'monitor@localhost')];
        $subject = (string) ($this->options['subjectPrefix'] ?? '') . $notification->title();
        $content = [
            'html' => '<pre style="font-family:monospace">' . htmlspecialchars($notification->text(), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</pre>',
            'alt' => $notification->text(),
        ];

        $failed = 0;

        foreach ($recipients as $recipient) {
            $to = is_array($recipient)
                ? [(string) ($recipient[0] ?? ''), (string) ($recipient[1] ?? '')]
                : [(string) $recipient, (string) $recipient];

            if (($this->sender)($from, $to, $subject, $content) !== true) {
                $failed++;
            }
        }

        if ($failed > 0) {
            throw new RuntimeException("EmailNotifier: {$failed} of " . count($recipients) . ' delivery(ies) failed.');
        }
    }
}
