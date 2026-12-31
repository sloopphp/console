<?php

declare(strict_types=1);

namespace Sloop\Console\Tests\Fixtures;

use Sloop\Console\Command;
use Sloop\Console\CommandResult;

#[Command('Return what the test wants')]
final readonly class Answer
{
    public function __construct(private CommandResult $result)
    {
    }

    public function run(): CommandResult
    {
        return $this->result;
    }
}
