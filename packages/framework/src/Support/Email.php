<?php

declare(strict_types=1);

namespace Mammu\Support;

use Closure;
use InvalidArgumentException;
use Mammu\Enum\Protocol;
use Mammu\Foundation\ConfigRepository;
use Mammu\Monitor\ExternalTarget;
use Mammu\Monitor\Monitor;
use RuntimeException;
use Throwable;

/**
 * Outbound SMTP email sender.
 *
 * Uses `phpmailer/phpmailer` when available, or an injectable `$sender`
 * callable for testing/custom transports. Never calls `echo` or `die`.
 */
final class Email {
    private Protocol $protocol = Protocol::Smtp;

    /** @var array<string, mixed> */
    private array $server;

    /** @var array<string, mixed> */
    private array $options;

    private bool $debug = false;
    private ?string $error = null;

    /** @var Closure(array<string, mixed>, array{0: string, 1: string}, array{0: string, 1: string}, string, array<string, mixed>, array<int|string, mixed>): bool|null */
    private ?Closure $sender;

    /**
     * @param array<string, mixed> $server
     * @param array<string, mixed> $options
     * @param callable(array<string, mixed>, array{0: string, 1: string}, array{0: string, 1: string}, string, array<string, mixed>, array<int|string, mixed>): bool|null $sender
     */
    public function __construct(
        array $server = [],
        array $options = [],
        bool $debug = false,
        private readonly ?Monitor $monitor = null,
        ?callable $sender = null,
    ) {
        $this->server = $server;
        $this->options = $options;
        $this->debug = $debug;
        $this->sender = $sender !== null ? Closure::fromCallable($sender) : null;

        if ($this->server === []) {
            $this->error = 'SMTP server configuration is missing.';
        }
    }

    public static function fromConfig(
        ConfigRepository $config,
        ?Monitor $monitor = null,
        ?callable $sender = null,
    ): self {
        $smtp = $config->get('smtp');

        if (!is_array($smtp) || empty($smtp['hostname'] ?? $smtp['host'] ?? null)) {
            return new self([], [], false, $monitor, $sender);
        }

        return new self($smtp, [], false, $monitor, $sender);
    }

    /**
     * @param array<string, mixed> $server
     * @param array<string, mixed> $options
     */
    public static function define(
        int|Protocol $protocol,
        array $server = [],
        array $options = [],
        bool $debug = false,
        ?Monitor $monitor = null,
        ?callable $sender = null,
    ): self {
        $email = new self($server, $options, $debug, $monitor, $sender);
        $email->protocol = $protocol instanceof Protocol ? $protocol : Protocol::from($protocol);

        return $email;
    }

    public function protocol(): Protocol {
        return $this->protocol;
    }

    /**
     * @param array{0: string, 1: string} $from    [name, email]
     * @param array{0: string, 1: string} $to      [name, email]
     * @param array<string, mixed>        $content ['html' => ..., 'alt' => ...]
     * @param array<int|string, mixed>    $attachs
     */
    public function send(
        array $from,
        array $to,
        string $subject,
        array $content,
        array $attachs = [],
    ): string|bool {
        if ($this->server === []) {
            $this->error = 'SMTP server configuration is missing.';

            return $this->error;
        }

        $host = (string) ($this->server['host'] ?? $this->server['hostname'] ?? '');

        if ($host === '') {
            $this->error = 'SMTP host is missing.';

            return $this->error;
        }

        try {
            $deliver = fn (): bool => $this->deliver($from, $to, $subject, $content, $attachs);
            $sent = $this->monitor !== null
                ? $this->monitor->trackExternal(
                    'mail',
                    ExternalTarget::smtp($host),
                    $deliver,
                    static fn (bool $ok): ?int => $ok ? 200 : null,
                )
                : $deliver();

            if ($sent) {
                $this->error = null;

                return true;
            }

            $this->error = 'Failed to send email.';

            return $this->error;
        } catch (Throwable $e) {
            $this->error = $e->getMessage() !== '' ? $e->getMessage() : get_class($e);

            return $this->error;
        }
    }

    public function getError(): ?string {
        return $this->error;
    }

    /**
     * @param array{0: string, 1: string} $from
     * @param array{0: string, 1: string} $to
     * @param array<string, mixed>        $content
     * @param array<int|string, mixed>    $attachs
     */
    private function deliver(
        array $from,
        array $to,
        string $subject,
        array $content,
        array $attachs,
    ): bool {
        if ($this->sender !== null) {
            return ($this->sender)($this->server, $from, $to, $subject, $content, $attachs);
        }

        $mailerClass = 'PHPMailer\\PHPMailer\\PHPMailer';

        if (!class_exists($mailerClass)) {
            throw new RuntimeException('phpmailer/phpmailer is required to send emails.');
        }

        $mail = new $mailerClass(true);
        $host = (string) ($this->server['host'] ?? $this->server['hostname'] ?? '');

        if ($this->debug && defined('PHPMailer\\PHPMailer\\SMTP::DEBUG_SERVER')) {
            $mail->SMTPDebug = constant('PHPMailer\\PHPMailer\\SMTP::DEBUG_SERVER');
        }

        $mail->isSMTP();
        $mail->Host = $host;
        $mail->SMTPAuth = true;
        $mail->Username = (string) ($this->server['user'] ?? $this->server['username'] ?? '');
        $mail->Password = (string) ($this->server['password'] ?? '');
        $mail->SMTPSecure = (string) ($this->server['encryption'] ?? $this->server['smtpSecure'] ?? 'tls');
        $mail->Port = (int) ($this->server['port'] ?? 587);

        if ($this->options !== []) {
            $mail->SMTPOptions = $this->options;
        }

        $mail->setFrom($from[1], $from[0]);
        $mail->addAddress($to[1], $to[0]);
        $mail->CharSet = 'UTF-8';
        $mail->isHTML(true);
        $mail->Subject = $subject;
        $mail->Body = (string) ($content['html'] ?? '');
        $mail->AltBody = !empty($content['alt'])
            ? (string) $content['alt']
            : 'Your email client does not support HTML messages.';

        foreach ($attachs as $file) {
            if (!is_array($file)) {
                $mail->addAttachment((string) $file);
                continue;
            }

            if (!isset($file['file'], $file['name']) || !is_string($file['file']) || !is_string($file['name'])) {
                throw new InvalidArgumentException('Invalid attachment specification.');
            }

            $bytes = file_get_contents($file['file']);

            if ($bytes === false) {
                throw new RuntimeException('Unable to read attachment file.');
            }

            $ext = isset($file['extension']) && is_string($file['extension']) ? '.' . $file['extension'] : '';
            $mail->addStringAttachment($bytes, $file['name'] . $ext);
        }

        return (bool) $mail->send();
    }
}
