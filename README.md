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

use App\Command\ExportUsers;
use Psr\Container\ContainerInterface;
use Sloop\Console\Console;

require __DIR__ . '/vendor/autoload.php';

exit(new Console(
    'jib',
    __DIR__,
    static fn (): ContainerInterface => require __DIR__ . '/bootstrap/container.php',
    ['export:users' => ExportUsers::class],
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

#[Command('Write the users to a file')]
final class ExportUsers
{
    public function run(
        Output $out,
        Project $project,
        #[Argument('Path of the file, from the root of the application')]
        string $path,
        #[Option('force', 'Overwrite the file')]
        bool $force = false,
    ): CommandResult {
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
$ php jib export:users var/users.csv --force
Created: var/users.csv
$ php jib export:users var/users.csv --json 2>/dev/null
{"error":{"message":"The file already exists.","errors":{"path":"var\/users.csv"}}}
```

`php jib` lists the commands. `php jib export:users --help` shows how to use one.

### Commands that come with this package

They create a class in an application of [sloopphp/framework](https://github.com/sloopphp/framework):

| Command | File |
|---|---|
| `make:controller User` | `src/Controllers/UserController.php`, with the methods that `Router::resource()` registers. Each one throws until you write it |
| `make:service User` | `src/Services/UserService.php`, an empty class |
| `make:model Item id:int order_id:int note:string:null` | `src/Models/Item.php`, a class for the rows of a query |

- `Admin/User` creates the class in a directory below. `UserController` and `UserService` are fine as names too.
- The namespace is the one that `autoload.psr-4` in your `composer.json` gives to `src/`.
- A file that is already there is never changed.
- With `--json`, the data is `{"files": […]}`, with the path from the root of the application.

A column of a model is `name:type`, or `name:type:null` if it can be `null`. The name is in snake_case or camelCase. The type is `int`, `float`, `string`, `bool`, `DateTimeImmutable` or `Number` (`BcMath\Number`). Choose the one that the `CastMode` of the connection gives: by default, dates and decimals are a `string`, and a flag is an `int`. `Result::toObjects()` matches a column with the parameter of the same name, so a column with an underscore keeps its name there and has a property in camelCase:

```php
final readonly class Item
{
    public int $orderId;

    public function __construct(
        public int $id,
        int $order_id,
        public ?string $note,
    ) {
        $this->orderId = $order_id;
    }
}
```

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
| 0 | `CommandResult::success()`, the list of the commands, or the help |
| 1 | `CommandResult::error()`, an exception, a fatal error of PHP, or a command that is declared or registered wrongly |
| 2 | The command line is wrong. Nothing has run. With `--help` after the name of a command, its help is shown instead |
| 141 | Whoever read the output is gone, such as `head` (not on Windows) |

A line of a command, the list or the help that cannot be written is an exception too, also with `--json`, when they go to the error output.

With `--json`, the output has one JSON document:

- Success: `{"data": …}`, with `null` if the command returned no data
- Failure: `{"error": {"message": …, "errors": …}}`, without `errors` if there are none or they cannot be encoded. An exception is in `errors.exception`, followed by those that caused it. The stack traces have no values of arguments

What the command writes to its `Output` goes to the error output, and so do warnings of PHP. Text that is printed in another way, such as with `echo`, goes there too while `Console` prepares the command and after `run()` has ended: when the class of the command is loaded, the application starts, the data is encoded, or the command is destroyed. `CommandResult::error()` and an exception are reported before the command is destroyed, so that the reason is not lost if it fails once more. A success is reported last.

`Console` answers for the document and the exit code in its own steps only: while it prepares the command, reports the result, lets go of the command and decides on the exit code. The rest is up to the application and the command: `run()` itself, what runs at the end of PHP, objects that something else still holds, settings of PHP that they or a `php.ini` change, and what does not pass the output buffers of PHP. Some examples:

- Text that `run()` prints with `echo`, or a class that is loaded there
- Text that is written to `STDOUT` itself, or printed after all output buffers have been closed
- Text that the file of the tool makes PHP print whenever any class is loaded, those of `Console` included
- `exit()`, which ends with its own code and without a document
- Shutdown functions, and destructors of objects that something else still holds, such as the data or the container. They can print and change the exit code after the document. An exception or a fatal error at the very end of PHP makes it 255, the exit code of PHP. That includes the destructor of a command that PHP has ended, because of a fatal error or because the output did not take what `run()` printed with `echo`
- `ignore_user_abort`. If it is on, PHP does not tell when the output does not take what is printed with `echo`, and the exit code can be 0
- An output that is not open for writing, on Windows. PHP does not always tell that it does not take what is printed with `echo`, and the exit code can be 0
- `zend.enable_gc`. If it is off, PHP destroys a command that refers to itself, such as with a closure that it keeps, only at its very end

PHP itself can write to the output in two cases:

- Memory runs out while a large text is moved to the error output. PHP writes that text to the output.
- `Console` sets `display_errors` and `zend.exception_ignore_args`. If a command changes them, or the application does and a fatal error follows while it starts, PHP can write its message to the output and the values of arguments to the stack trace.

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
