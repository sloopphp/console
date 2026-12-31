<?php

declare(strict_types=1);

namespace Sloop\Console\Tests\Fixtures;

use Sloop\Console\Command;
use Sloop\Console\CommandResult;
use Sloop\Console\Option;

#[Command('Pick')]
final class Pick
{
    /**
     * @param list<string|float|null> $tags
     * @param list<int>               $sizes
     */
    public function run(
        #[Option('tag', 'Tag')]
        array $tags = ['a', null, 'b', INF],
        #[Option('level', 'Level')]
        Level $level = Level::Low,
        #[Option('size', 'Size')]
        array $sizes = [1, 2],
    ): CommandResult {
        // A closure in a method of an anonymous class, for the stack trace.
        new class () {
            public function warn(): never
            {
                (static fn (): never => throw new \RuntimeException((string) \ini_get('display_errors')))();
            }
        }->warn();
    }
}
