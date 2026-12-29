<?php

declare(strict_types=1);

namespace Sloop\Console;

use Attribute;

/**
 * Marks a parameter of run() as an argument, given by its position on the command line.
 *
 * The parameter is a string, an int, an enum with values, or an array that takes
 * the rest of the arguments as a list of strings. One with a default value, or
 * one that can be null, may be left out.
 */
#[Attribute(Attribute::TARGET_PARAMETER)]
final readonly class Argument
{
    /**
     * Describe the argument.
     *
     * @param string $description What the argument is, shown in the help
     */
    public function __construct(public string $description)
    {
    }
}
