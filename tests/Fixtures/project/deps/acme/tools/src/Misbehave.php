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
        match ($how) {
            'warn'    => trigger_error('A warning', E_USER_WARNING),
            'memory'  => $this->fillMemory(),
            'exit' => $this->exitAfterASilencedWarning(),
            'lines'   => $this->writeLines($out),
            default   => $out->line($project->basePath),
        };

        return CommandResult::success(['how' => $how]);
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

    private function writeLines(Output $out): void
    {
        for ($line = 0; $line < 100_000; $line++) {
            $out->line('line ' . $line);
        }
    }
}
