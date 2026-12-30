# Sloop Console

Commands for the command line, declared with PHP types, found in the installed packages, with JSON output for scripts and AI agents.

> **Status**: Early development

## Requirements

- PHP 8.5+ and what [sloopphp/terminal](https://github.com/sloopphp/terminal) requires
- Composer 2

## Installation

The package is not on Packagist. Add the repositories to your `composer.json`:

```json
{
    "repositories": [
        { "type": "vcs", "url": "https://github.com/sloopphp/console" },
        { "type": "vcs", "url": "https://github.com/sloopphp/terminal" }
    ],
    "require": {
        "sloopphp/console": "dev-main",
        "sloopphp/terminal": "dev-main"
    }
}
```

## Usage

Put a file with the name of the tool, here `jib`, in the root of the application:

```php
#!/usr/bin/env php
<?php

declare(strict_types=1);

use App\Command\MakeController;
use Psr\Container\ContainerInterface;
use Sloop\Console\Console;

require __DIR__ . '/vendor/autoload.php';

exit(new Console(
    'jib',
    __DIR__,
    static fn (): ContainerInterface => require __DIR__ . '/bootstrap/container.php',
    ['make:controller' => MakeController::class],
)->run($argv));
```

A command is a class with `#[Command]` and a method `run()`:

```php
use Sloop\Console\Argument;
use Sloop\Console\Command;
use Sloop\Console\CommandResult;
use Sloop\Console\Option;
use Sloop\Console\Project;
use Sloop\Terminal\Output;

#[Command('Create a controller')]
final class MakeController
{
    public function run(
        Output $out,
        Project $project,
        #[Argument('Name of the class')]
        string $name,
        #[Option('force', 'Overwrite the file')]
        bool $force = false,
    ): CommandResult {
        $path = 'app/Controllers/' . $name . '.php';
        if (!$force && file_exists($project->basePath . '/' . $path)) {
            return CommandResult::error('The file already exists.', ['path' => $path]);
        }
        // ...
        $out->line('Created: ', $path);

        return CommandResult::success(['path' => $path]);
    }
}
```

```console
$ php jib make:controller User --force
Created: app/Controllers/User.php
$ php jib make:controller User --json 2>/dev/null
{"error":{"message":"The file already exists.","errors":{"path":"app\/Controllers\/User.php"}}}
```

`php jib` lists the commands. `php jib make:controller --help` shows how to use one.

### Arguments and options

The type of a parameter of `run()` decides what the command line can give it:

| Type | Command line |
|---|---|
| `string` | Any text |
| `int` | A whole number, such as `5` or `-3` |
| An enum with values | One of the values |
| `bool` | An option without a value. Its default is `false` |
| `array` | A list of texts. An argument takes the rest of the line, an option can be repeated |

- A parameter is required unless it has a default value or can be `null`.
- Only `Output` and `Project` need no attribute.
- Write an option as `--name=value` or `--name value`, before or after the arguments. The second form takes the next word whatever it looks like. There are no short options.
- Everything after `--` is an argument, also when it starts with a hyphen.
- An option that is given twice with different values is an error, unless it is an `array`.
- Every command has `--help`, `--json`, `--color` and `--no-color`.

### Services

A command receives services in its constructor. The function you give to `Console` is called only for a command whose constructor has parameters, and the command is then taken from the container by its class name. The other commands work even when the application does not start.

### Commands of a package

A package lists its commands in its `composer.json`, under the name of the tool:

```json
{
    "extra": {
        "sloop": {
            "jib": {
                "acme:import": "Acme\\Import\\ImportCommand"
            }
        }
    }
}
```

They are there as soon as the package is installed. A name that is registered twice does not run at all, so that no package can replace a command of another one. Register one of the classes under another name in the file of the tool.

### Result

| Exit code | Meaning |
|---|---|
| 0 | `CommandResult::success()` |
| 1 | `CommandResult::error()`, an exception, a fatal error of PHP, or a command that is declared or registered wrongly |
| 2 | The command line is wrong. Nothing has run |
| 141 | Whoever read the output is gone, such as `head` (not on Windows) |

An exception or a fatal error in a shutdown function of the application ends with 255, the exit code of PHP. A shutdown function that calls `exit()` decides the exit code, also after an error. A line of a command, the list or the help that cannot be written is an exception too, also with `--json`, when they go to the error output.

With `--json`, the output has one JSON document. What the command writes to its `Output` goes to the error output, and so do warnings of PHP and what the application prints while it starts.

- Success: `{"data": …}`, with `null` if the command returned no data
- Failure: `{"error": {"message": …, "errors": …}}`, without `errors` if there are none. An exception is in `errors.exception`, followed by those that caused it. The stack traces have no values of arguments

Some things are up to the application and the command:

- What a command prints with `echo` or writes to `STDOUT` itself is not moved.
- A command that calls `exit()` gives no document.
- `display_errors` and `zend.exception_ignore_args` are set for the run. If a command sets them itself, PHP can write its messages to the output, and the values of arguments in the stack trace of a fatal error. The same goes for a fatal error while the application starts, if the application has set them; its message only gets to the output if memory has run out.

## Development

```bash
composer install
git config core.hooksPath .githooks       # check commit messages, scan for secrets
.claude/quality-gate.sh                   # static checks and tests
.claude/quality-gate.sh --with-mutation   # also run mutation testing
```

The hooks run from the branch you have checked out, so read the changes to `.githooks/` before you check out a branch from a fork.

## License

MIT License. See [LICENSE](LICENSE) for details.
