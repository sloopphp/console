<?php

declare(strict_types=1);

namespace Sloop\Console\Tests\Fixtures;

use InvalidArgumentException;
use RuntimeException;
use Sloop\Console\Command;
use Sloop\Console\CommandResult;

#[Command('Throw')]
final class Explode
{
    public function run(): CommandResult
    {
        throw $this->withCause('hunter2');
    }

    private function withCause(string $password): RuntimeException
    {
        return new RuntimeException('It broke.', previous: new InvalidArgumentException('The cause.', \strlen($password)));
    }
}
