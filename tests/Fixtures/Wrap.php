<?php

declare(strict_types=1);

namespace Sloop\Console\Tests\Fixtures;

use RuntimeException;
use Sloop\Console\Command;
use Sloop\Console\CommandResult;
use Sloop\Terminal\Output;
use Sloop\Terminal\WriteException;

#[Command('Say something, and throw an exception of its own if that fails')]
final class Wrap
{
    public function run(Output $out): CommandResult
    {
        try {
            $out->line('Something');
        } catch (WriteException $exception) {
            throw new RuntimeException('It did not work.', previous: $exception);
        }

        return CommandResult::success();
    }
}
