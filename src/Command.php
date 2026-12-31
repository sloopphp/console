<?php

declare(strict_types=1);

namespace Sloop\Console;

use Attribute;

/**
 * Marks a class as a command and describes it.
 *
 * The class has a public method run() that returns a CommandResult. The name of
 * the command is not written here but where the command is registered.
 */
#[Attribute(Attribute::TARGET_CLASS)]
final readonly class Command
{
    /**
     * Describe the command.
     *
     * @param string $description What the command does, shown in the list and in its help
     */
    public function __construct(public string $description)
    {
    }
}
