<?php

declare(strict_types=1);

use Mammu\Monitor\ExceptionDescriber;
use PDOException;
use RuntimeException;

it('describes an exception without leaking trace arguments', function (): void {
    $exception = new RuntimeException('Visible message');
    $described = ExceptionDescriber::describe($exception);

    expect($described['exception_class'])->toBe(RuntimeException::class)
        ->and($described['message'])->toBe('Visible message')
        ->and($described['file'])->toBe($exception->getFile())
        ->and($described['line_no'])->toBe($exception->getLine())
        ->and($described['trace_hash'])->toMatch('/^[0-9a-f]{40}$/')
        ->and($described['trace'])->not->toContain('Visible message');
});

it('can omit the exception message', function (): void {
    $described = ExceptionDescriber::describe(new RuntimeException('secret'), false);

    expect($described['message'])->toBe('')
        ->and($described['trace'])->not->toContain('secret');
});

it('scrubs values from PDO exception messages', function (): void {
    $described = ExceptionDescriber::describe(new PDOException("Duplicate entry 'jane@example.com' for key 'users.email'"));

    expect($described['message'])->not->toContain('jane@example.com')
        ->and($described['message'])->toContain('Duplicate entry');
});

it('describes a fatal error with an empty trace', function (): void {
    $described = ExceptionDescriber::fatal([
        'type' => E_ERROR,
        'message' => "boom in 'secret'\nStack trace:\n#0 {main}",
        'file' => '/app/index.php',
        'line' => 42,
    ]);

    expect($described['exception_class'])->toBe('FatalError')
        ->and($described['trace'])->toBe('')
        ->and($described['line_no'])->toBe(42)
        ->and($described['message'])->not->toContain('Stack trace')
        ->and($described['message'])->not->toContain('secret');
});

it('scrubs common database value formats', function (string $message): void {
    $scrubbed = ExceptionDescriber::scrubMessage($message);

    expect($scrubbed)->not->toContain('secret@example.com')
        ->and($scrubbed)->not->toContain('customer')
        ->and($scrubbed)->not->toContain('1234');
})->with([
    "Duplicate entry 'secret@example.com' for key 'users.email'",
    "SQLSTATE[22001]: value: 'secret@example.com' for column 'email'",
    'Error converting the varchar value \'secret@example.com\' to data type int.',
    'Key (email)=(secret@example.com) already exists.',
    'value is (customer=1234)',
]);

it('keeps structural words when scrubbing', function (): void {
    $scrubbed = ExceptionDescriber::scrubMessage("Duplicate entry 'x' for key 'users.email'");

    expect($scrubbed)->toContain('Duplicate entry')
        ->and($scrubbed)->toContain('?')
        ->and($scrubbed)->not->toContain("'x'");
});
