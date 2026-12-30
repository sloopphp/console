<?php

declare(strict_types=1);

namespace Sloop\Console\Tests\Fixtures;

use Sloop\Console\Command;
use Sloop\Console\CommandResult;

#[Command('Leave buffers open')]
final class LeaveOpen
{
    public function run(): CommandResult
    {
        ob_start();
        ob_start();
        echo 'Left open';

        return CommandResult::success();
    }
}
