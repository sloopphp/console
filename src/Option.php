<?php

declare(strict_types=1);

namespace Sloop\Console;

use Attribute;

/**
 * Marks a parameter of run() as an option, given as --name=value or --name value.
 *
 * The parameter is a string, an int, an enum with values, a bool for an option
 * without a value, or an array for one that can be given several times.
 */
#[Attribute(Attribute::TARGET_PARAMETER)]
final readonly class Option
{
    /**
     * Name and describe the option.
     *
     * @param string $name        Name without the hyphens before it, in lower-case letters, digits and single hyphens
     * @param string $description What the option does, shown in the help
     */
    public function __construct(public string $name, public string $description)
    {
    }
}
