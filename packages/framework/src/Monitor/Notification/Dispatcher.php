<?php

declare(strict_types=1);

namespace Mammu\Monitor\Notification;

use Closure;
use InvalidArgumentException;
use Mammu\Monitor\Config;
use Mammu\Monitor\Notification\Channels\DiscordNotifier;
use Mammu\Monitor\Notification\Channels\EmailNotifier;
use Mammu\Monitor\Notification\Channels\LogNotifier;
use Mammu\Monitor\Notification\Channels\SlackNotifier;
use Mammu\Monitor\Notification\Channels\TeamsNotifier;
use Mammu\Monitor\Notification\Channels\WebhookNotifier;
use Mammu\Support\ConfigKeys;
use Throwable;

/**
 * Monitor alert engine.
 *
 * Reads `settings.monitor.notifiers`, decides which entries match the request
 * (`Rules`), applies the throttle and delivers to the notifier. It never throws:
 * a notifier failure goes to `error_log` (only the error class and the entry
 * name, never a URL or message) and does not block the others.
 *
 * Each entry (key = name, used by the throttle and the log):
 *   'channel' => 'log'|'webhook'|'slack'|'teams'|'discord'
 *     or 'class' => App\Alerts\Mine::class (NotifierInterface; receives the options in the constructor)
 *     or 'callback' => fn (Notification $n) => ...
 *   'when' => [...]            (see Rules; default: status >= 500 and fatal)
 *   'throttleSeconds' => 300   (0 disables; one alert per fingerprint per window)
 *   'enabled' => true
 *   + the channel options (webhookUrl, ...), all at the same level
 *
 * The `email` channel arrives with `Support\Email` (`CP-03-T05`).
 */
final class Dispatcher {
    private const CHANNELS = [
        'log' => LogNotifier::class,
        'webhook' => WebhookNotifier::class,
        'slack' => SlackNotifier::class,
        'teams' => TeamsNotifier::class,
        'discord' => DiscordNotifier::class,
        'email' => EmailNotifier::class,
    ];

    public const DEFAULT_THROTTLE_SECONDS = 300;

    private ?ThrottleInterface $throttle;

    /** @var array<string, NotifierInterface> */
    private array $instances = [];

    public function __construct(
        private readonly Config $config,
        ?ThrottleInterface $throttle = null,
    ) {
        $this->throttle = $throttle;
    }

    /** Test seam/extension: replaces the throttle (null restores the default). */
    public function useThrottle(?ThrottleInterface $throttle): void {
        $this->throttle = $throttle;
    }

    /** Drops cached notifier instances (call between worker runs). */
    public function reset(): void {
        $this->instances = [];
    }

    /**
     * Active, normalized entries (camelCase keys). Empty when no `notifiers` are
     * configured: the cheap check made on every request.
     *
     * @return array<string, array<string, mixed>>
     */
    public function entries(): array {
        $raw = $this->config->get('notifiers');

        if (!is_array($raw) || $raw === []) {
            return [];
        }

        $entries = [];

        foreach ($raw as $name => $entry) {
            if (!is_array($entry) || (array_key_exists('enabled', $entry) && !$entry['enabled'])) {
                continue;
            }

            $entries[(string) $name] = ConfigKeys::camelize($entry, ['headers', 'when', 'options']);
        }

        return $entries;
    }

    /**
     * Entries whose rules match the request facts.
     *
     * @param array<string, array<string, mixed>> $entries
     * @param array<string, mixed>                $facts
     * @return array<string, array<string, mixed>>
     */
    public function matching(array $entries, array $facts): array {
        $matched = [];

        foreach ($entries as $name => $entry) {
            try {
                if (Rules::matches((array) ($entry['when'] ?? []), $facts)) {
                    $matched[$name] = $entry;
                }
            } catch (Throwable) {
                // Malformed rule: the entry simply does not fire.
            }
        }

        return $matched;
    }

    /**
     * @param array<string, array<string, mixed>> $entries entries already filtered by matching()
     */
    public function send(array $entries, Notification $notification): void {
        foreach ($entries as $name => $entry) {
            try {
                $seconds = isset($entry['throttleSeconds']) && is_numeric($entry['throttleSeconds'])
                    ? (int) $entry['throttleSeconds']
                    : self::DEFAULT_THROTTLE_SECONDS;
                $suppressed = $this->throttle()->acquire($name . '|' . $notification->fingerprint, $seconds);

                if ($suppressed === null) {
                    continue;
                }

                $this->notifier($name, $entry)->notify($notification->withSuppressed($suppressed));
            } catch (Throwable $e) {
                error_log("[Mammu][monitor] notifier '{$name}' failed: " . get_class($e));
            }
        }
    }

    private function throttle(): ThrottleInterface {
        return $this->throttle ??= new Throttle();
    }

    /**
     * @param array<string, mixed> $entry
     */
    private function notifier(string $name, array $entry): NotifierInterface {
        if (isset($this->instances[$name])) {
            return $this->instances[$name];
        }

        $options = array_diff_key(
            $entry,
            array_flip(['channel', 'class', 'callback', 'when', 'throttleSeconds', 'enabled']),
        );

        if (isset($entry['options']) && is_array($entry['options'])) {
            $options = $entry['options'] + $options;
        }

        if (isset($entry['callback']) && is_callable($entry['callback'])) {
            $notifier = new class (Closure::fromCallable($entry['callback'])) implements NotifierInterface {
                public function __construct(
                    private readonly Closure $callback,
                ) {
                }

                public function notify(Notification $notification): void {
                    ($this->callback)($notification);
                }
            };
        } else {
            $class = isset($entry['class']) && is_string($entry['class'])
                ? $entry['class']
                : (self::CHANNELS[(string) ($entry['channel'] ?? '')] ?? null);

            if ($class === null || !is_subclass_of($class, NotifierInterface::class)) {
                throw new InvalidArgumentException('Notifier entry without a valid channel/class/callback.');
            }

            $notifier = new $class($options);
        }

        return $this->instances[$name] = $notifier;
    }
}
