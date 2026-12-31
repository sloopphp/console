<?php

declare(strict_types=1);

namespace Sloop\Console;

/**
 * An entry that names no command that could run.
 *
 * @internal Used by CommandRegistry.
 */
final readonly class BrokenRegistration
{
    /**
     * Say what is wrong with an entry.
     *
     * @param string|null $name   Name of the entry, or null if the whole table is wrong
     * @param string      $source Package or file that registers it
     * @param string      $reason What is wrong
     */
    public function __construct(public ?string $name, public string $source, public string $reason)
    {
    }
}
