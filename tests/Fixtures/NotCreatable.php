<?php

declare(strict_types=1);

namespace Sloop\Console\Tests\Fixtures;

use Sloop\Console\Command;
use Sloop\Console\CommandResult;

#[Command('Abstract')]
abstract class NotCreatable
{
    public function run(): CommandResult
    {
        return CommandResult::success();
    }
}
