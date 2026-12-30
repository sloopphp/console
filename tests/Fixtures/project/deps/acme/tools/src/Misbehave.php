<?php

declare(strict_types=1);

namespace Acme;

use Sloop\Console\Argument;
use Sloop\Console\Command;
use Sloop\Console\CommandResult;
use Sloop\Console\Project;
use Sloop\Terminal\Output;
use SplDoublyLinkedList;

#[Command('Do what a command should not do')]
final class Misbehave
{
    /**
     * Not freed when PHP gives up the call that filled it. A list, as an array
     * would ask for a large block at the end and leave the small ones free.
     *
     * @var SplDoublyLinkedList<string>|null
     */
    private static ?SplDoublyLinkedList $kept = null;

    public function run(Output $out, Project $project, #[Argument('What to do')] string $how): CommandResult
    {
        if ($how === 'fail') {
            $out->line('Trying.');

            return CommandResult::error('It did not work.', ['how' => $how]);
        }
        match ($how) {
            'warn'    => trigger_error('A warning', E_USER_WARNING),
            'memory'  => $this->fillMemory(),
            'time'    => $this->waitWith('hunter2'),
            'exit'    => $this->exitAfterASilencedWarning(),
            'lines'   => $this->writeLines($out),
            'echo', 'open', 'stuck' => $this->echoLines($how),
            default   => $out->line($project->basePath),
        };

        return CommandResult::success($how === 'large' ? [$this->largeText()] : ['how' => $how]);
    }

    private function largeText(): string
    {
        // Enough for the document, but not for the copy that is written.
        ini_set('memory_limit', '64M');

        return str_repeat('x', 25 * 1024 * 1024);
    }

    private function waitWith(#[Argument('')] string $password): never
    {
        set_time_limit(1);
        while (true) {
            $password .= '';
        }
    }

    private function fillMemory(): void
    {
        ini_set('memory_limit', '16M');
        self::$kept = new SplDoublyLinkedList();
        for ($count = 0; $count < 1_000_000; $count++) {
            self::$kept->push(str_repeat('x', 100));
        }
    }

    private function exitAfterASilencedWarning(): never
    {
        $level = error_reporting(0);
        trigger_error('A silenced warning', E_USER_WARNING);
        error_reporting($level);

        exit(7);
    }

    private function echoLines(string $how): void
    {
        if ($how !== 'echo') {
            ob_start(null, 0, $how === 'open' ? \PHP_OUTPUT_HANDLER_STDFLAGS : 0);
        }
        for ($line = 0; $line < 100_000; $line++) {
            echo 'line ' . $line . "\n";
        }
    }

    private function writeLines(Output $out): void
    {
        for ($line = 0; $line < 100_000; $line++) {
            $out->line('line ' . $line);
        }
    }
}
