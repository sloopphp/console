<?php

declare(strict_types=1);

namespace Sloop\Console\Tests\Fixtures;

use Sloop\Console\Argument;
use Sloop\Console\Command;
use Sloop\Console\CommandResult;

#[Command('Move files')]
final class Move
{
    /**
     * @param list<string> $files
     */
    public function run(#[Argument('How many times')] Only $times, #[Argument('Files to move')] array $files = []): CommandResult
    {
        return CommandResult::success(['times' => $times, 'files' => $files]);
    }
}
