<?php

declare(strict_types=1);

// PHP looks for a function in the namespace of the caller first, so Console calls these.

namespace Sloop\Console;

use Closure;
use Sloop\Console\Tests\Fixtures\Shutdown;

function register_shutdown_function(Closure $callback): void
{
    Shutdown::$registered[] = $callback;
}

/**
 * @return array{type: int, message: string, file: string, line: int}|null
 */
function error_get_last(): ?array
{
    return Shutdown::$error;
}
