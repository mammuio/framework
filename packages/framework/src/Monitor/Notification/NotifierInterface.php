<?php

declare(strict_types=1);

namespace Mammu\Monitor\Notification;

/**
 * Destination of a monitor alert (Slack, e-mail, webhook, ...).
 *
 * The project implements this interface (or uses a ready channel from
 * `Channels/`) and registers it in `settings.monitor.notifiers`. It runs on
 * shutdown, after the response to the client; an exception thrown here is
 * contained and logged and never reaches the application.
 */
interface NotifierInterface {
    public function notify(Notification $notification): void;
}
