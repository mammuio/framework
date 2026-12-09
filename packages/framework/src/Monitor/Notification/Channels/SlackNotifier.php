<?php

declare(strict_types=1);

namespace Mammu\Monitor\Notification\Channels;

use Mammu\Monitor\Notification\Notification;

/**
 * Slack (Incoming Webhook). Extra options: `mention` (e.g. `<!here>` or
 * `<@U123>`, prefixes the message), `username` and `channel`.
 */
final class SlackNotifier extends WebhookChannel {
    /**
     * @return array<string, mixed>
     */
    protected function payload(Notification $notification): array {
        $mention = isset($this->options['mention']) && is_string($this->options['mention'])
            ? $this->options['mention'] . ' '
            : '';
        $payload = [
            'text' => $mention . ':rotating_light: ' . $notification->title() . "\n```" . $notification->text() . '```',
        ];

        foreach (['username', 'channel'] as $key) {
            if (!empty($this->options[$key]) && is_string($this->options[$key])) {
                $payload[$key] = $this->options[$key];
            }
        }

        return $payload;
    }
}
