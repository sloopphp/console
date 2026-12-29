<?php

declare(strict_types=1);

namespace Sloop\Console\Tests\Fixtures;

use Sloop\Console\Command;
use Sloop\Console\CommandResult;

#[Command('Say nothing')]
final class Quiet
{
    public function run(): CommandResult
    {
        return CommandResult::success();
    }
}
