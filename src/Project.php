<?php

declare(strict_types=1);

namespace Sloop\Console;

/**
 * Where the application is, for commands that write files into it.
 *
 * A command receives it as a parameter of run() and works even when the
 * configuration of the application is broken.
 */
final readonly class Project
{
    /**
     * Name the root directory.
     *
     * @param string $basePath Absolute path to the root of the application
     */
    public function __construct(public string $basePath)
    {
    }
}
