<?php

declare(strict_types=1);

namespace Sloop\Console\Tests\Fixtures;

use Closure;

/**
 * Keeps what Console registers for the end of the process, so that a test can run it.
 */
final class Shutdown
{
    /**
     * @var list<Closure>
     */
    public static array $registered = [];

    /**
     * @var array{type: int, message: string, file: string, line: int}|null
     */
    public static ?array $error = null;
}
