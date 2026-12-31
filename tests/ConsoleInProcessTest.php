<?php

declare(strict_types=1);

namespace Sloop\Console\Tests;

use ArrayObject;
use DomainException;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Sloop\Console\CommandResult;
use Sloop\Console\Console;
use Sloop\Console\Project;
use Sloop\Console\Runner;
use Sloop\Console\Tests\Fixtures\Answer;
use Sloop\Console\Tests\Fixtures\ScriptedContainer;
use Sloop\Console\Tests\Fixtures\Shutdown;

/**
 * Covers what ConsoleTest covers in other processes, where Infection cannot put a mutant.
 */
final class ConsoleInProcessTest extends TestCase
{
    private string $displayErrors;

    private string $ignoreArguments;

    public static function setUpBeforeClass(): void
    {
        require_once __DIR__ . '/Fixtures/shutdown_functions.php';
    }

    protected function setUp(): void
    {
        $this->displayErrors   = (string) \ini_get('display_errors');
        $this->ignoreArguments = (string) \ini_get('zend.exception_ignore_args');
        ini_set('zend.exception_ignore_args', '0');
        Shutdown::$registered = [];
        Shutdown::$error      = null;
    }

    protected function tearDown(): void
    {
        ini_set('display_errors', $this->displayErrors);
        ini_set('zend.exception_ignore_args', $this->ignoreArguments);
    }

    private function runQuietCommand(): ScriptedContainer
    {
        $container = new ScriptedContainer(new Answer(CommandResult::success()));
        $console   = new Console('jib', '/app', static fn (): ContainerInterface => $container, ['answer' => Answer::class]);
        self::assertSame(0, $console->run(['/app/jib', 'answer']));

        return $container;
    }

    public function testCommandRunsWithErrorsOfPhpOnTheErrorOutput(): void
    {
        self::assertSame([Answer::class], $this->runQuietCommand()->asked);
        self::assertSame('stderr', \ini_get('display_errors'));
        self::assertSame('1', \ini_get('zend.exception_ignore_args'));
    }

    public function testApplicationStartsWithErrorsOfPhpOnTheErrorOutput(): void
    {
        ini_set('display_errors', '1');
        /**
         * @var ArrayObject<int, string|false> $seen
         */
        $seen      = new ArrayObject();
        $container = static function () use ($seen): ContainerInterface {
            $seen[] = \ini_get('display_errors');
            $seen[] = \ini_get('zend.exception_ignore_args');
            ini_set('zend.exception_ignore_args', '0');

            return new ScriptedContainer(new Answer(CommandResult::success()));
        };
        new Console('jib', '/app', $container, ['answer' => Answer::class])->run(['/app/jib', 'answer']);

        self::assertSame(['stderr', '1'], $seen->getArrayCopy());
        self::assertSame('1', \ini_get('zend.exception_ignore_args'));
    }

    public function testErrorsOfPhpStayOnTheErrorOutputAfterAnApplicationThatFailedToStart(): void
    {
        $container = static function (): never {
            ini_set('display_errors', '1');
            ini_set('zend.exception_ignore_args', '0');

            throw new DomainException('No database.');
        };
        $errors    = fopen('php://memory', 'w+');
        $output    = fopen('php://memory', 'w+');
        self::assertIsResource($errors);
        self::assertIsResource($output);

        self::assertSame(1, new Runner('jib', new Project('/app'), $container, ['answer' => Answer::class], $output, $errors)->run(['answer']));
        self::assertSame(['stderr', '1'], [\ini_get('display_errors'), \ini_get('zend.exception_ignore_args')]);
    }

    public function testNothingHappensAtTheEndOfARunWithoutAFatalError(): void
    {
        $this->runQuietCommand();
        self::assertCount(1, Shutdown::$registered);

        (Shutdown::$registered[0])();

        self::assertCount(1, Shutdown::$registered);
    }

    public function testFatalErrorFreesMemoryAndSetsTheExitCodeLast(): void
    {
        $this->runQuietCommand();
        Shutdown::$error = ['type' => E_ERROR, 'message' => 'Out of memory', 'file' => '', 'line' => 0];
        $before          = memory_get_usage();

        (Shutdown::$registered[0])();

        self::assertLessThan($before - 200_000, memory_get_usage());
        self::assertCount(2, Shutdown::$registered);
    }
}
