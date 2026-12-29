<?php

declare(strict_types=1);

namespace Sloop\Console;

use ArrayObject;
use Closure;
use Psr\Container\ContainerInterface;
use TypeError;

/**
 * Entry of a command line tool.
 *
 * The file of the tool, such as `jib` in the root of an application, creates it
 * and ends with the exit code that run() returns.
 */
final readonly class Console
{
    /**
     * Bytes that are kept to answer after the memory limit was reached.
     *
     * @var int
     */
    private const int RESERVE = 262_144;

    /**
     * Name the tool, the application and its commands.
     *
     * The commands of the installed packages are found by themselves: they are
     * under extra.sloop and the name of the tool in the composer.json of a package.
     *
     * @param string                        $name      Name of the tool, such as jib
     * @param string                        $basePath  Absolute path to the root of the application
     * @param Closure(): ContainerInterface $container Creates the application and returns its container. Called only for a command whose constructor has parameters
     * @param array<string, class-string>   $commands  Commands of the application, as name => class
     */
    public function __construct(
        private string $name,
        private string $basePath,
        private Closure $container,
        private array $commands = [],
    ) {
    }

    /**
     * Run a command line.
     *
     * Warnings and errors of PHP go to the error output from here on, so that
     * they do not end up in what the command prints.
     *
     * @param  list<string> $argv Command line as PHP gives it, starting with the file of the tool
     * @return int          Exit code: 0 for success, 1 for a failure, 2 for a wrong command line, 141 if whoever read the output is gone
     * @throws TypeError    If STDOUT or STDERR has been closed
     */
    public function run(array $argv): int
    {
        ini_set('display_errors', 'stderr');
        // PHP writes the stack trace of a fatal error itself.
        ini_set('zend.exception_ignore_args', '1');
        $runner  = new Runner($this->name, new Project($this->basePath), $this->container, $this->commands, STDOUT, STDERR);
        $reserve = new ArrayObject([str_repeat("\0", self::RESERVE)]);
        register_shutdown_function(static function () use ($runner, $reserve): void {
            $reserve->exchangeArray([]);
            if ($runner->fatal(error_get_last())) {
                // From a second function, which runs after those the application has registered.
                register_shutdown_function(static fn (): never => exit(Runner::FAILURE));
            }
        });

        return $runner->run(\array_slice($argv, 1));
    }
}
