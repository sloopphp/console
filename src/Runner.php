<?php

declare(strict_types=1);

namespace Sloop\Console;

use Closure;
use JsonException;
use LogicException;
use Psr\Container\ContainerInterface;
use RuntimeException;
use Sloop\Terminal\Output;
use Sloop\Terminal\WriteException;
use Throwable;
use TypeError;

/**
 * Finds a command, runs it and turns how it ended into an exit code.
 *
 * @internal Used by Console.
 */
final class Runner
{
    /**
     * The command did what it was asked to do.
     *
     * @var int
     */
    private const int SUCCESS = 0;

    /**
     * The command did not do what it was asked to do.
     *
     * @var int
     */
    public const int FAILURE = 1;

    /**
     * The command line is wrong, and nothing has run.
     *
     * @var int
     */
    private const int USAGE = 2;

    /**
     * What a shell reports for a program that SIGPIPE (13) ended: 128 and the number of the signal.
     *
     * @var int
     */
    private const int BROKEN_PIPE = 141;

    /**
     * Types of the errors that end PHP and that nobody can catch.
     *
     * @var int
     */
    private const int FATAL = \E_ERROR | \E_PARSE | \E_CORE_ERROR | \E_COMPILE_ERROR | \E_USER_ERROR | \E_RECOVERABLE_ERROR;

    /**
     * Reporter of the current run.
     *
     * @var Reporter
     */
    private Reporter $reporter;

    /**
     * Prepare a run.
     *
     * @param  string                  $tool      Name of the tool, such as jib
     * @param  Project                 $project   Where the application is
     * @param  Closure(): mixed        $container Creates the application and returns its container
     * @param  array<array-key, mixed> $commands  Commands of the application, as name => class
     * @param  resource                $output    Output of the process
     * @param  resource                $errors    Error output of the process
     * @param  string|null             $installed Path to the installed.json of Composer, or null to find it
     * @throws TypeError               If the output or the error output is not an open stream
     */
    public function __construct(
        private readonly string $tool,
        private readonly Project $project,
        private readonly Closure $container,
        private readonly array $commands,
        private readonly mixed $output,
        private readonly mixed $errors,
        private readonly ?string $installed = null,
    ) {
        $this->reporter = new Reporter($output, $errors, GlobalFlags::guess([]));
    }

    /**
     * Run a command line.
     *
     * @param  list<string> $words Words of the command line, without the name of the tool
     * @return int          Exit code
     * @throws TypeError    If the output or the error output is not an open stream
     */
    public function run(array $words): int
    {
        // Until the line is read for the command, an error can only be reported by what the line looks like.
        $this->reporter = new Reporter($this->output, $this->errors, GlobalFlags::guess($words));
        try {
            return $this->reportingExceptions($words);
        } catch (Throwable $exception) {
            return $this->afterFailedReport($exception);
        }
    }

    /**
     * Answer for an error that PHP does not let anybody catch.
     *
     * @param  array{type: int, message: string, file?: string, line?: int}|null $error Last error of PHP, from error_get_last()
     * @return bool                                                              Whether it is such an error, so that the exit code must be FAILURE
     */
    public function fatal(?array $error): bool
    {
        if ($error === null || ($error['type'] & self::FATAL) === 0) {
            return false;
        }

        try {
            // The first line only: a stack trace with values of arguments can follow.
            $this->reporter->fatal(explode("\n", $error['message'])[0]);
        } catch (Throwable) {
            // The output is gone. The exit code still tells that the command failed.
        }

        return true;
    }

    /**
     * Run a command line and report what it throws.
     *
     * @param  list<string>     $words Words of the command line, without the name of the tool
     * @return int              Exit code
     * @throws JsonException    If the report cannot be encoded as JSON
     * @throws RuntimeException If PCRE fails on a text
     * @throws TypeError        If the output or the error output has been closed
     * @throws WriteException   If one of them does not take what is written
     */
    private function reportingExceptions(array $words): int
    {
        try {
            return $this->dispatch($words);
        } catch (WriteException $exception) {
            throw $exception;
        } catch (UsageException $exception) {
            $this->reporter->failure($exception->getMessage());
            $this->reporter->note('Run "' . $this->tool . '" to list the commands, or "' . $this->tool . ' <command> --help" to see how to use one.');

            return self::USAGE;
        } catch (DeclarationException $exception) {
            $this->reporter->failure($exception->getMessage());
        } catch (Throwable $exception) {
            $this->reporter->exception($exception);
        }

        return self::FAILURE;
    }

    /**
     * Find out what the command line asks for and do it.
     *
     * @param  list<string>         $words Words of the command line, without the name of the tool
     * @return int                  Exit code
     * @throws DeclarationException If the command cannot run the way it is declared
     * @throws JsonException        If the data of the command cannot be encoded as JSON
     * @throws LogicException       If the container returns something else than the command
     * @throws RuntimeException     If the installed packages cannot be read, or PCRE fails on a text
     * @throws Throwable            Whatever the application or the command throws
     * @throws TypeError            If the output or the error output has been closed
     * @throws UsageException       If the command line is wrong
     * @throws WriteException       If the output or the error output does not take what is written
     */
    private function dispatch(array $words): int
    {
        [$name, $rest] = LineParser::splitName($words);
        if ($name === null) {
            // Refuses what contradicts itself.
            LineParser::flags($rest);
            $this->list($this->registry());

            return self::SUCCESS;
        }

        $registered = $this->registry()->find($name);
        try {
            $command = CommandSignature::of($registered->class);
        } catch (DeclarationException $exception) {
            throw new DeclarationException('The command "' . $name . '" of ' . $registered->source . ' cannot run. ' . $exception->getMessage(), previous: $exception);
        }

        $help = new Help($this->tool, $name, $command);
        $line = $this->parse($command, $rest, $help);
        if ($line === null) {
            return self::SUCCESS;
        }
        $this->reporter = new Reporter($this->output, $this->errors, $line->flags);
        if ($line->flags->help) {
            $this->showHelp($help);

            return self::SUCCESS;
        }

        return $this->finish($this->call($command, $line));
    }

    /**
     * Read the command line, or show the help if it was asked for in a line that is wrong.
     *
     * @param  CommandSignature $command Command to run
     * @param  list<string>     $words   Words, without the names of the tool and of the command
     * @param  Help             $help    Help of the command
     * @return ParsedLine|null  Null if the help was shown
     * @throws JsonException    If the help cannot be encoded as JSON
     * @throws RuntimeException If PCRE fails on a text
     * @throws TypeError        If the output has been closed
     * @throws UsageException   If the line is wrong
     * @throws WriteException   If the output does not take the help
     */
    private function parse(CommandSignature $command, array $words, Help $help): ?ParsedLine
    {
        try {
            return LineParser::parse($command, $words);
        } catch (UsageException $exception) {
            if (!GlobalFlags::guess($words)->help) {
                throw new UsageException($exception->getMessage() . "\n" . $help->usage(), previous: $exception);
            }
        }
        $this->showHelp($help);

        return null;
    }

    /**
     * Collect the commands.
     *
     * @return CommandRegistry
     * @throws RuntimeException If the installed packages cannot be read
     */
    private function registry(): CommandRegistry
    {
        return new CommandRegistry($this->tool, $this->installed ?? InstalledPackages::file(), $this->commands);
    }

    /**
     * Create the command and call it.
     *
     * @param  CommandSignature $command Command to run
     * @param  ParsedLine       $line    Command line that fits it
     * @return CommandResult
     * @throws LogicException   If the container returns something else than the command
     * @throws Throwable        Whatever the application or the command throws
     */
    private function call(CommandSignature $command, ParsedLine $line): CommandResult
    {
        $arguments = [];
        foreach ($command->parameters as $parameter) {
            $arguments[] = match ($parameter->kind) {
                ParameterKind::Output  => $this->reporter->lines,
                ParameterKind::Project => $this->project,
                default                => $line->values[$parameter->label()] ?? $parameter->default,
            };
        }

        // Only a command that takes something from the application pays for it, and breaks with it.
        $class  = $command->class;
        $object = $command->needsApplication ? $this->fromApplication($class) : new $class();
        if (!$object instanceof $class || !\is_callable([$object, 'run'])) {
            throw new LogicException('The container of the application returned ' . get_debug_type($object) . ' for ' . $class . '.');
        }
        $result = $object->run(...$arguments);
        \assert($result instanceof CommandResult);

        return $result;
    }

    /**
     * Create the application and take a command from its container.
     *
     * @param  class-string   $class Class of the command
     * @return mixed          What the container returned
     * @throws LogicException If the function that creates the application does not return a container
     * @throws Throwable      Whatever the application throws
     */
    private function fromApplication(string $class): mixed
    {
        $container = ($this->container)();
        if (!$container instanceof ContainerInterface) {
            // Such as the 1 that `require` returns for a file without a return.
            throw new LogicException('The function that creates the application must return a ' . ContainerInterface::class . ', got ' . get_debug_type($container) . '.');
        }

        return $container->get($class);
    }

    /**
     * Report the result of a command.
     *
     * @param  CommandResult    $result Result of the command
     * @return int              Exit code
     * @throws JsonException    If its data cannot be encoded as JSON
     * @throws RuntimeException If PCRE fails on a text
     * @throws TypeError        If the output or the error output has been closed
     * @throws WriteException   If one of them does not take the report
     */
    private function finish(CommandResult $result): int
    {
        if ($result->message === null) {
            $this->reporter->success($result->data);

            return self::SUCCESS;
        }
        $this->reporter->failure($result->message, $result->data ?? []);

        return self::FAILURE;
    }

    /**
     * Show the help of a command.
     *
     * @param  Help             $help Help of the command
     * @return void
     * @throws JsonException    If it cannot be encoded as JSON
     * @throws RuntimeException If PCRE fails on a text
     * @throws TypeError        If the output has been closed
     * @throws WriteException   If the output does not take it
     */
    private function showHelp(Help $help): void
    {
        $this->reporter->success($help->data());
        $help->write($this->reporter->lines);
    }

    /**
     * List the commands, and on the error output those that cannot run.
     *
     * @param  CommandRegistry  $registry Commands to list
     * @return void
     * @throws JsonException    If the list cannot be encoded as JSON
     * @throws RuntimeException If PCRE fails on a text
     * @throws TypeError        If the output or the error output has been closed
     * @throws WriteException   If one of them does not take the list
     */
    private function list(CommandRegistry $registry): void
    {
        $broken   = $registry->broken();
        $commands = [];
        foreach ($registry->commands() as $registered) {
            try {
                $commands[] = ['name' => $registered->name, 'description' => CommandSignature::of($registered->class)->description];
            } catch (DeclarationException $exception) {
                $broken[] = new BrokenRegistration($registered->name, $registered->source, $exception->getMessage());
            }
        }

        $this->reporter->success(['commands' => $commands, 'broken' => $broken]);
        $this->writeList($this->reporter->lines, $commands);
        foreach ($broken as $entry) {
            $this->reporter->note(($entry->name === null ? 'The commands' : 'The command "' . $entry->name . '"') . ' of ' . $entry->source . ' cannot run. ' . $entry->reason);
        }
    }

    /**
     * Write the list for people.
     *
     * @param  Output                                         $output   Output to write to
     * @param  list<array{name: string, description: string}> $commands Commands that can run
     * @return void
     * @throws RuntimeException                               If PCRE fails on a text
     * @throws TypeError                                      If the output has been closed
     * @throws WriteException                                 If the output does not take the list
     */
    private function writeList(Output $output, array $commands): void
    {
        $output->line('Usage: ' . $this->tool . ' <command> [arguments] [options]');
        $output->line();
        if ($commands === []) {
            $output->line('There are no commands.');
        } else {
            $output->table(['Command', 'Description'], array_map(array_values(...), $commands));
        }
        $output->line();
        Help::writeOptions($output, []);
    }

    /**
     * End a run that could not write what it had to.
     *
     * @param  Throwable $exception What happened
     * @return int       Exit code
     */
    private function afterFailedReport(Throwable $exception): int
    {
        // EPIPE: whoever read the output, such as `head`, has all it wanted.
        if (str_contains($exception->getMessage(), ' errno=32 ')) {
            return self::BROKEN_PIPE;
        }

        try {
            $this->reporter->note($exception->getMessage());
        } catch (Throwable) {
            // The error output is gone too, so there is nobody to tell.
        }

        return self::FAILURE;
    }
}
