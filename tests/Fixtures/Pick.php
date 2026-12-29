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
     * @param list<string|null> $tags
     */
    public function run(
        #[Option('tag', 'Tag')]
        array $tags = ['a', 'b', null],
        #[Option('level', 'Level')]
        Level $level = Level::Low,
    ): CommandResult {
        // A method of an anonymous class, for the stack trace.
        new class () {
            public function warn(): never
            {
                throw new \RuntimeException((string) \ini_get('display_errors'));
            }
        }->warn();
    }
}
