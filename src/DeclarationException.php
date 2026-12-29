<?php

declare(strict_types=1);

namespace Sloop\Console;

use LogicException;

/**
 * A command is declared in a way that it cannot run.
 *
 * @internal Console turns it into a message and exit code 1.
 */
final class DeclarationException extends LogicException
{
}
