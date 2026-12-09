<?php

declare(strict_types=1);

namespace Mammu\Monitor\Notification\Channels;

use Mammu\Monitor\Notification\Notification;
use Mammu\Monitor\Notification\NotifierInterface;

/** Writes the alert to `error_log` (useful in dev or as a second destination). */
final class LogNotifier implements NotifierInterface {
    public function notify(Notification $notification): void {
        error_log('[Mammu][monitor][alert] ' . str_replace("\n", ' | ', $notification->text()));
    }
}
