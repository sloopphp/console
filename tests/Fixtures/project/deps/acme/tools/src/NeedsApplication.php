<?php

declare(strict_types=1);

namespace Acme;

use Sloop\Console\Command;
use Sloop\Console\CommandResult;
use stdClass;

#[Command('Need the application')]
final readonly class NeedsApplication
{
    public function __construct(private stdClass $service)
    {
    }

    public function run(): CommandResult
    {
        return CommandResult::success([$this->service]);
    }
}
