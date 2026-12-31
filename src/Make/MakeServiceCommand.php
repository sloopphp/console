<?php

declare(strict_types=1);

namespace Sloop\Console\Make;

use RuntimeException;
use Sloop\Console\Argument;
use Sloop\Console\Command;
use Sloop\Console\CommandResult;
use Sloop\Console\Project;
use Sloop\Terminal\Output;

/**
 * Creates an empty service: `jib make:service`.
 */
#[Command('Create a service')]
final readonly class MakeServiceCommand
{
    /**
     * Create the file.
     *
     * @param  Output           $out     Output for the path of the file
     * @param  Project          $project Where the application is
     * @param  string           $name    Name of the service, with or without "Service" at the end
     * @return CommandResult    With the path of the file, from the root of the application, as "files", or an error if the service cannot be created
     * @throws RuntimeException If the file cannot be written, or PHP cannot be started to check it
     */
    public function run(
        Output $out,
        Project $project,
        #[Argument('Name of the service, such as User or Admin/User')]
        string $name,
    ): CommandResult {
        return new ClassFile('Services', 'Service')->create(
            $out,
            $project,
            $name,
            static fn (string $class): string => 'final readonly class ' . $class . "\n{\n}\n",
        );
    }
}
