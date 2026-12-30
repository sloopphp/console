<?php

declare(strict_types=1);

namespace Acme;

use Sloop\Console\Argument;
use Sloop\Console\Command;
use Sloop\Console\CommandResult;

#[Command('Print while it is created')]
final class NoisyStart
{
    public function __construct()
    {
        ini_set('display_errors', '1');
        echo "Starting.\n";
        trigger_error('A warning of the start', E_USER_WARNING);
        $words = $_SERVER['argv'] ?? null;
        if (\is_array($words) && \in_array('fatal', $words, true)) {
            // PHP refuses to load it.
            class_exists(Mismatch::class);
        }
    }

    public function run(#[Argument('How to start')] string $how): CommandResult
    {
        return CommandResult::success(['how' => $how]);
    }
}
