<?php

declare(strict_types=1);

namespace Sloop\Console\Tests\Fixtures;

use RuntimeException;
use Sloop\Console\Argument;
use Sloop\Console\Command;
use Sloop\Console\CommandResult;

#[Command('Leave buffers open')]
final class LeaveOpen
{
    public function run(#[Argument('What to leave open')] string $what = 'buffers'): CommandResult
    {
        ob_start($what === 'broken' ? static fn (): never => throw new RuntimeException('It cannot be closed.') : null);
        ob_start();
        echo 'Left open';

        return CommandResult::success();
    }
}
