<?php

declare(strict_types=1);

namespace Sloop\Console\Tests\Fixtures;

use Closure;
use DomainException;
use RuntimeException;
use Sloop\Console\Argument;
use Sloop\Console\Command;
use Sloop\Console\CommandResult;

#[Command('Fail when the command goes')]
final class Unfinished
{
    private ?Closure $self = null;

    public function __destruct()
    {
        echo 'Cleaning up';

        throw new RuntimeException('It could not be finished.');
    }

    public function run(#[Argument('How it ends')] string $how = 'success'): CommandResult
    {
        // Only the garbage collector can destroy an object that refers to itself.
        $this->self = fn (): ?Closure => $this->self;

        return match ($how) {
            'throw' => throw new DomainException('There is no disk.'),
            'error' => CommandResult::error('The disk is full.'),
            default => CommandResult::success(['done' => true]),
        };
    }
}
