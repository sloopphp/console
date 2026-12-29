<?php

declare(strict_types=1);

namespace Sloop\Console\Tests\Fixtures;

use Sloop\Console\Argument;
use Sloop\Console\Command;
use Sloop\Console\CommandResult;
use Sloop\Console\Option;

#[Command('Copy files')]
final class Copy
{
    /**
     * @param list<string> $files
     * @param list<string> $skip
     */
    public function run(
        #[Argument('Files to copy')]
        array $files,
        #[Option('to', 'Where to')]
        string $to,
        #[Option('limit', 'At most')]
        ?int $limit = null,
        #[Option('prefix', 'Put before the names')]
        string $prefix = '',
        #[Option('skip', 'Leave out')]
        ?array $skip = null,
    ): CommandResult {
        return CommandResult::success(['files' => $files, 'to' => $to, 'limit' => $limit, 'prefix' => $prefix, 'skip' => $skip]);
    }
}
