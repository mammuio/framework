<?php

declare(strict_types=1);

namespace Mammu\Monitor\Notification\Channels;

use Mammu\Monitor\Notification\Notification;

/** Discord (channel webhook). Respects the 2000-character Discord limit. */
final class DiscordNotifier extends WebhookChannel {
    /**
     * @return array<string, mixed>
     */
    protected function payload(Notification $notification): array {
        return [
            'content' => mb_substr(
                '🚨 ' . $notification->title() . "\n```\n" . $notification->text() . "\n```",
                0,
                2000,
            ),
        ];
    }
}
