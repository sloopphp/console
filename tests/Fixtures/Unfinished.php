<?php

declare(strict_types=1);

namespace Sloop\Console\Tests\Fixtures;

use RuntimeException;
use Sloop\Console\Command;
use Sloop\Console\CommandResult;
use Sloop\Console\Option;

#[Command('Fail when the command goes')]
final class Unfinished
{
    public function __destruct()
    {
        echo 'Cleaning up';

        throw new RuntimeException('It could not be finished.');
    }

    public function run(#[Option('full', 'Run out of space')] bool $full = false): CommandResult
    {
        return $full ? CommandResult::error('The disk is full.') : CommandResult::success(['done' => true]);
    }
}
