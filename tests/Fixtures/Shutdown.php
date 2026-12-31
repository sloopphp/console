<?php

declare(strict_types=1);

namespace Sloop\Console\Tests\Fixtures;

use Closure;

/**
 * Keeps what Console registers for the end of the process, so that a test can run it, and sets what PHP tells about its state.
 */
final class Shutdown
{
    /**
     * @var list<Closure>
     */
    public static array $registered = [];

    /**
     * @var array{type: int, message: string, file: string, line: int, trace?: mixed}|null
     */
    public static ?array $error = null;

    /**
     * Position of an output buffer that PHP would not let anybody close.
     */
    public static ?int $stuck = null;
}
