<?php

declare(strict_types=1);

namespace Sloop\Console;

/**
 * A name on the command line and the class behind it.
 *
 * @internal Used by CommandRegistry.
 */
final readonly class RegisteredCommand
{
    /**
     * Register a class under a name.
     *
     * @param string $name   Name on the command line
     * @param string $class  Class of the command, not loaded yet
     * @param string $source Package or file that registers it
     */
    public function __construct(public string $name, public string $class, public string $source)
    {
    }
}
