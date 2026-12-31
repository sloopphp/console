<?php

declare(strict_types=1);

// PHP looks for a function in the namespace of the caller first, so Console and Runner call these.

namespace Sloop\Console;

use Closure;

use function ob_get_status as statusOfPhp;

use Sloop\Console\Tests\Fixtures\Shutdown;

function register_shutdown_function(Closure $callback): void
{
    Shutdown::$registered[] = $callback;
}

/**
 * @return array{type: int, message: string, file: string, line: int, trace?: mixed}|null
 */
function error_get_last(): ?array
{
    return Shutdown::$error;
}

/**
 * @return array<array-key, mixed>
 */
function ob_get_status(bool $isFull): array
{
    $status = statusOfPhp($isFull);
    if (Shutdown::$stuck !== null && \is_array($status[Shutdown::$stuck] ?? null)) {
        $status[Shutdown::$stuck]['flags'] = 0;
    }

    return $status;
}
