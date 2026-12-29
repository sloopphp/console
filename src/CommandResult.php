<?php

declare(strict_types=1);

namespace Sloop\Console;

/**
 * How a command ended, with the data that --json prints.
 */
final readonly class CommandResult
{
    /**
     * Create a result.
     *
     * @param string|null                  $message Why the command failed, or null if it succeeded
     * @param array<array-key, mixed>|null $data    Data of a success, or details of a failure
     */
    private function __construct(public ?string $message, public ?array $data)
    {
    }

    /**
     * The command did what it was asked to do. It ends with exit code 0.
     *
     * @param  array<array-key, mixed>|null $data What --json prints as "data"
     * @return self
     */
    public static function success(?array $data = null): self
    {
        return new self(null, $data);
    }

    /**
     * The command could not do what it was asked to do. It ends with exit code 1.
     *
     * @param  string                  $message Why, for the person who ran it
     * @param  array<array-key, mixed> $errors  Details that --json prints as "errors"
     * @return self
     */
    public static function error(string $message, array $errors = []): self
    {
        return new self($message, $errors);
    }
}
