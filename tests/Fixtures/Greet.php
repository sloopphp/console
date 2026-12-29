<?php

declare(strict_types=1);

namespace Sloop\Console\Tests\Fixtures;

use Sloop\Console\Argument;
use Sloop\Console\Command;
use Sloop\Console\CommandResult;
use Sloop\Console\Option;
use Sloop\Console\Project;
use Sloop\Terminal\Output;

#[Command('Greet somebody')]
final class Greet
{
    /**
     * @param list<string> $tags
     */
    public function run(
        Output $out,
        #[Argument('Who to greet')]
        string $name,
        Project $project,
        #[Argument('How loud')]
        ?Level $level = null,
        #[Option('greeting', 'What to say')]
        string $greeting = 'Hello',
        #[Option('times', 'How often')]
        int $times = 1,
        #[Option('tone', 'How to say it')]
        Tone $tone = Tone::Plain,
        #[Option('loud', 'Say it loud')]
        bool $loud = false,
        #[Option('tag', 'Tag to add')]
        array $tags = [],
    ): CommandResult {
        $out->line($greeting . ', ' . $name);

        return CommandResult::success([
            'name'     => $name,
            'level'    => $level,
            'greeting' => $greeting,
            'times'    => $times,
            'tone'     => $tone,
            'loud'     => $loud,
            'tags'     => $tags,
            'project'  => $project->basePath,
        ]);
    }
}
