<?php

declare(strict_types=1);

namespace Sloop\Console\Tests\Fixtures;

use RuntimeException;
use Sloop\Console\Command;
use Sloop\Console\CommandResult;

#[Command('Fail when the command goes')]
final class Unfinished
{
    public function __destruct()
    {
        throw new RuntimeException('It could not be finished.');
    }

    public function run(): CommandResult
    {
        return CommandResult::success(['done' => true]);
    }
}
