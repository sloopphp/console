<?php

declare(strict_types=1);

namespace Sloop\Console\Tests\Fixtures;

use Sloop\Console\Command;
use Sloop\Console\CommandResult;
use Sloop\Console\Option;

#[Command('Print while it is created')]
final class Chatty
{
    public function __construct()
    {
        echo 'Starting';
    }

    public function run(#[Option('to', 'Whom to tell')] string $listener = ''): CommandResult
    {
        return CommandResult::success(['to' => $listener]);
    }
}
