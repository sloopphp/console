<?php

declare(strict_types=1);

namespace Sloop\Console;

use RuntimeException;

/**
 * The command line is wrong, so the command has not run.
 *
 * @internal Console turns it into a message and exit code 2.
 */
final class UsageException extends RuntimeException
{
}
