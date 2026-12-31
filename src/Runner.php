<?php

declare(strict_types=1);

namespace Sloop\Console;

use ArrayObject;
use Closure;
use JsonException;
use LogicException;
use Psr\Container\ContainerInterface;
use RuntimeException;
use Sloop\Terminal\Output;
use Sloop\Terminal\WriteException;
use stdClass;
use Throwable;
use TypeError;
use WeakReference;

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
     * Bytes printed by others that are kept before they are moved.
     *
     * @var int
     */
    private const int PIECE = 65_536;

    /**
     * What run() holds until it ends, or null before the first run.
     *
     * @var WeakReference<stdClass>|null
     */
    private ?WeakReference $running = null;

    /**
     * Reporter of the current run.
     *
     * @var Reporter
     */
    private Reporter $reporter;

    /**
     * Whether the line has been read for the command, as far as it can be, so that the reporter is no guess any more.
     *
     * @var bool
     */
    private bool $isRead = false;

    /**
     * Last error of PHP when run() ended, which has not ended PHP even if its type says so.
     *
     * OPcache leaves such an error when it cannot compile a file.
     *
     * @var array{type: int, message: string, file?: string, line?: int}|null
     */
    private ?array $survived = null;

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
        $this->isRead   = false;
        // PHP lets go of it when this method ends, by exit() too, but not when a fatal error or a failed echo ends PHP.
        $running       = new stdClass();
        $this->running = WeakReference::create($running);
        try {
            return $this->reportingExceptions($words);
        } catch (Throwable $exception) {
            return $this->afterFailedReport($exception);
        } finally {
            $this->survived = self::withoutTrace(error_get_last());
            // For the shutdown functions and destructors: the application or the command may have changed them.
            self::keepErrorsApart();
        }
    }

    /**
     * Send the messages of PHP to the error output, without the values of arguments in a stack trace.
     *
     * PHP writes the stack trace of a fatal error itself.
     *
     * @return void
     */
    public static function keepErrorsApart(): void
    {
        ini_set('display_errors', 'stderr');
        ini_set('zend.exception_ignore_args', '1');
    }

    /**
     * Answer for an error that PHP does not let anybody catch.
     *
     * The last error need not be that one: a function that ran at the end of PHP can have raised another.
     * PHP also ends, without any error, when the output does not take what is printed with echo.
     *
     * @param  array{type: int, message: string, file?: string, line?: int}|null $error   Last error of PHP, from error_get_last()
     * @param  int                                                               $aborted 1 if the output has failed, from connection_aborted()
     * @return int|null                                                          Exit code, or null if there is no such error
     */
    public function fatal(?array $error, int $aborted): ?int
    {
        $isKnown = $error !== null && ($error['type'] & self::FATAL) !== 0;
        if ($this->running?->get() === null && (!$isKnown || self::withoutTrace($error) === $this->survived)) {
            return null;
        }
        if (!$isKnown && $aborted === 1 && $this->reporter->isGone()) {
            return self::BROKEN_PIPE;
        }

        $message = 'A fatal error of PHP ended the command.';
        if ($isKnown) {
            // The first line only: a stack trace can follow.
            $message = explode("\n", $error['message'])[0];
        } elseif ($aborted === 1) {
            // PHP says nothing about it.
            $message = 'Could not write to the output.';
            $this->reporter->move($message);
        }

        try {
            $this->reporter->fatal($message);
        } catch (Throwable) {
            // The output is gone. The exit code still tells that the command failed.
        }

        return self::FAILURE;
    }

    /**
     * Leave out the stack trace of an error of PHP, which the same error does not have any more at the end of PHP.
     *
     * @param  array{type: int, message: string, file?: string, line?: int, trace?: mixed}|null $error Error, from error_get_last()
     * @return array{type: int, message: string, file?: string, line?: int}|null
     */
    private static function withoutTrace(?array $error): ?array
    {
        unset($error['trace']);

        return $error;
    }

    /**
     * Run a command line and report what it throws.
     *
     * @param  list<string>     $words Words of the command line, without the name of the tool
     * @return int              Exit code
     * @throws JsonException    If the report cannot be encoded as JSON
     * @throws RuntimeException If PCRE fails on a text
     * @throws TypeError        If the output or the error output has been closed
     * @throws WriteException   If the output does not take the report
     */
    private function reportingExceptions(array $words): int
    {
        $level = ob_get_level();
        try {
            return $this->dispatch($words);
        } catch (Throwable $exception) {
            return $this->failed($exception);
        } finally {
            // If PHP closed what has been left open, a text that the output does not take would end it with an exit code of its own.
            self::closeBuffers($level);
        }
    }

    /**
     * Report an exception.
     *
     * @param  Throwable        $exception What was thrown
     * @return int              Exit code
     * @throws JsonException    If the report cannot be encoded as JSON
     * @throws RuntimeException If PCRE fails on a text
     * @throws TypeError        If the output or the error output has been closed
     * @throws WriteException   If the output does not take the report
     */
    private function failed(Throwable $exception): int
    {
        if ($exception instanceof UsageException) {
            $this->reporter->failure($exception->getMessage());
            $this->reporter->note('Run "' . $this->tool . '" to list the commands, or "' . $this->tool . ' <command> --help" to see how to use one.');

            return self::USAGE;
        }
        if ($exception instanceof DeclarationException) {
            $this->reporter->failure($exception->getMessage());

            return self::FAILURE;
        }
        if ($this->reporter->isUnread($exception)) {
            return self::BROKEN_PIPE;
        }
        $this->reporter->exception($exception);

        return self::FAILURE;
    }

    /**
     * Close the output buffers above a level.
     *
     * @param  int  $level Number of buffers to leave open
     * @return void
     */
    private static function closeBuffers(int $level): void
    {
        foreach (array_reverse(array_column(\array_slice(ob_get_status(true), $level), 'flags')) as $flags) {
            if (!\is_int($flags) || ($flags & \PHP_OUTPUT_HANDLER_REMOVABLE) === 0) {
                // Only PHP itself can close this one, when it ends.
                return;
            }
            ob_end_flush();
        }
    }

    /**
     * Find out what the command line asks for and do it.
     *
     * Only what run() of the command prints itself reaches the output with JSON.
     * Loading the classes, starting the application, encoding the data and
     * letting go of the command after run() has ended run code of others, too.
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
        $level = ob_get_level();
        // Until the line is read, --json can be the value of an option or the flag, so whatever has it gets the buffer.
        $call = $this->aside(fn (): ?Closure => $this->prepare($words), \in_array('--json', $words, true));
        if ($call === null) {
            return self::SUCCESS;
        }
        try {
            $result = $call();
        } catch (Throwable $exception) {
            $result = $exception;
        }
        $command = new ArrayObject([$call]);
        unset($call);

        return $this->settle($result, $command, $level);
    }

    /**
     * Report how a command ended, and clean up after it.
     *
     * Closing what it has left open and letting go of it can still fail. The reason of
     * a failure must not get lost, so that is reported first, but a success comes last.
     *
     * @param  CommandResult|Throwable                    $result  Result of the command, or what it threw
     * @param  ArrayObject<int, Closure(): CommandResult> $command What holds the command
     * @param  int                                        $level   Number of output buffers that were open before
     * @return int                                        Exit code
     * @throws JsonException                              If its data cannot be encoded as JSON
     * @throws RuntimeException                           If PCRE fails on a text
     * @throws Throwable                                  Whatever a buffer or the destructor of the command throws
     * @throws TypeError                                  If the output or the error output has been closed
     * @throws WriteException                             If one of them does not take the report
     */
    private function settle(CommandResult|Throwable $result, ArrayObject $command, int $level): int
    {
        $isJson  = $this->reporter->isJson();
        $code    = self::SUCCESS;
        $success = null;
        try {
            if ($result instanceof Throwable) {
                $code = $this->aside(fn (): int => $this->failed($result), $isJson);
            } elseif ($result->message !== null) {
                $code = self::FAILURE;
                $this->aside(fn () => $this->reporter->failure($result->message, $result->data ?? []), $isJson);
            } else {
                $success = fn () => $this->reporter->success($result->data);
            }
        } finally {
            try {
                // Not aside: this is what run() has printed itself.
                self::closeBuffers($level);
            } finally {
                $this->aside(static fn () => self::letGo($command), $isJson);
            }
        }
        if ($success !== null) {
            $this->aside($success, $isJson);
        }

        return $code;
    }

    /**
     * Do something during which nothing but the JSON document may get to the output, if that is for JSON in the end.
     *
     * What is printed goes to the error output in pieces, which can end within a line
     * or a character. If memory runs out here, PHP drops what has not been moved. If it
     * runs out while a piece is moved, PHP writes that piece to the output.
     *
     * @template T
     * @param  Closure(): T $task      What to do
     * @param  bool         $mayBeJson Whether the output can be for JSON
     * @return T            What it returned
     * @throws Throwable    Whatever it throws
     */
    private function aside(Closure $task, bool $mayBeJson): mixed
    {
        if (!$mayBeJson) {
            return $task();
        }

        $level = ob_get_level();
        ob_start($this->divert(...), self::PIECE);
        try {
            return $task();
        } finally {
            // If the line could not be read, the guess stands.
            $this->isRead = true;
            // The task can have closed the buffer, or left others open in it.
            self::closeBuffers($level);
        }
    }

    /**
     * Move what was printed to the error output, unless it is known that the output is not for JSON.
     *
     * A piece that comes before the line is read cannot wait for the answer.
     *
     * @param  string $printed Text that was printed
     * @return string What may go to the output
     */
    private function divert(string $printed): string
    {
        if ($this->isRead && !$this->reporter->isJson()) {
            return $printed;
        }
        $this->reporter->move($printed);

        return '';
    }

    /**
     * Do all that comes before the command runs, or show what the command line asks for instead.
     *
     * @param  list<string>                    $words Words of the command line, without the name of the tool
     * @return (Closure(): CommandResult)|null Runs the command. Null if there is nothing to run
     * @throws DeclarationException            If the command cannot run the way it is declared
     * @throws JsonException                   If the list or the help cannot be encoded as JSON
     * @throws LogicException                  If the application has no container
     * @throws RuntimeException                If the installed packages cannot be read, or PCRE fails on a text
     * @throws Throwable                       Whatever the application or the constructor of the command throws
     * @throws TypeError                       If the output or the error output has been closed
     * @throws UsageException                  If the command line is wrong
     * @throws WriteException                  If the output or the error output does not take what is written
     */
    private function prepare(array $words): ?Closure
    {
        [$name, $rest] = LineParser::splitName($words);
        if ($name === null) {
            // Refuses what contradicts itself.
            LineParser::flags($rest);
            $this->list($this->registry());

            return null;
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
            return null;
        }
        $this->reporter = new Reporter($this->output, $this->errors, $line->flags);
        $this->isRead   = true;
        if ($line->flags->help) {
            $this->showHelp($help);

            return null;
        }

        return $this->create($command, $line);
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
            $withValue      = array_filter($command->options(), static fn (Parameter $option): bool => $option->type !== ParameterType::Flag);
            $flags          = GlobalFlags::guess($words, array_column($withValue, 'name'));
            $this->reporter = new Reporter($this->output, $this->errors, $flags);
            if (!$flags->help) {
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
     * Create the command.
     *
     * @param  CommandSignature         $command Command to run
     * @param  ParsedLine               $line    Command line that fits it
     * @return Closure(): CommandResult Runs it. Throws a LogicException if the container returned something else than the command
     * @throws LogicException           If the application has no container
     * @throws Throwable                Whatever the application or the constructor of the command throws
     */
    private function create(CommandSignature $command, ParsedLine $line): Closure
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
        // The application may have changed the settings while it started.
        self::keepErrorsApart();

        return static function () use ($object, $class, $arguments): CommandResult {
            $result = $object instanceof $class && \is_callable([$object, 'run']) ? $object->run(...$arguments) : null;
            // A command cannot return anything else: CommandSignature has checked the return type.
            if (!$result instanceof CommandResult) {
                throw new LogicException('The container of the application returned ' . get_debug_type($object) . ' for ' . $class . '.');
            }

            return $result;
        };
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
     * Let go of a command, also if it refers to itself, such as with a closure that it keeps.
     *
     * @param  ArrayObject<int, Closure(): CommandResult> $command What holds the command
     * @return void
     * @throws Throwable                                  Whatever its destructor throws
     */
    private static function letGo(ArrayObject $command): void
    {
        try {
            $command->exchangeArray([]);
        } finally {
            gc_collect_cycles();
        }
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
        $help->write($this->reporter->lines);
        $this->reporter->description($help->data());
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

        $this->writeList($this->reporter->lines, $commands);
        $this->reporter->description(['commands' => $commands, 'broken' => $broken]);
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
        if ($this->reporter->isUnread($exception)) {
            return self::BROKEN_PIPE;
        }

        try {
            $this->reporter->note($exception->getMessage());
        } catch (Throwable) {
            // The error output is closed too, so there is nobody to tell.
        }

        return self::FAILURE;
    }
}
