<?php

declare(strict_types=1);

namespace Sloop\Console\Tests\Fixtures;

use Sloop\Console\Command;
use Sloop\Console\CommandResult;
use Sloop\Terminal\Output;

#[Command('Fail')]
final class Fail
{
    public function run(Output $out): CommandResult
    {
        $out->line('Trying.');

        return CommandResult::error('The file already exists.', ['path' => 'app/User.php']);
    }
}
