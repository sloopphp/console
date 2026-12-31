<?php

declare(strict_types=1);

namespace Sloop\Console;

/**
 * A command line that fits a command.
 *
 * @internal Returned by LineParser.
 */
final readonly class ParsedLine
{
    /**
     * Keep the values.
     *
     * @param GlobalFlags          $flags  Options that every command has
     * @param array<string, mixed> $values Values of the arguments and options that were given, under Parameter::label()
     */
    public function __construct(public GlobalFlags $flags, public array $values)
    {
    }
}
