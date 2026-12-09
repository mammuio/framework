<?php

declare(strict_types=1);

namespace Mammu\Monitor\Notification\Channels;

use Mammu\Monitor\Notification\Notification;

/** Microsoft Teams (connector webhook, MessageCard format). */
final class TeamsNotifier extends WebhookChannel {
    /**
     * @return array<string, mixed>
     */
    protected function payload(Notification $notification): array {
        return [
            '@type' => 'MessageCard',
            '@context' => 'https://schema.org/extensions',
            'summary' => $notification->title(),
            'themeColor' => 'D13438',
            'title' => $notification->title(),
            'text' => str_replace("\n", "\n\n", $notification->text()),
        ];
    }
}
