<?php

declare(strict_types=1);

namespace Sloop\Console\Tests;

use ArrayObject;
use Closure;
use DomainException;
use JsonSerializable;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use RuntimeException;
use Sloop\Console\CommandResult;
use Sloop\Console\Project;
use Sloop\Console\Runner;
use Sloop\Console\Tests\Fixtures\Answer;
use Sloop\Console\Tests\Fixtures\Chatty;
use Sloop\Console\Tests\Fixtures\Copy;
use Sloop\Console\Tests\Fixtures\Explode;
use Sloop\Console\Tests\Fixtures\Fail;
use Sloop\Console\Tests\Fixtures\Greet;
use Sloop\Console\Tests\Fixtures\LeaveOpen;
use Sloop\Console\Tests\Fixtures\Move;
use Sloop\Console\Tests\Fixtures\Pick;
use Sloop\Console\Tests\Fixtures\Quiet;
use Sloop\Console\Tests\Fixtures\ScriptedContainer;
use Sloop\Console\Tests\Fixtures\Shutdown;
use Sloop\Console\Tests\Fixtures\Unfinished;
use Sloop\Console\Tests\Fixtures\Wrap;
use Sloop\Terminal\Output;
use Sloop\Terminal\WriteException;

final class RunnerTest extends TestCase
{
    private const array COMMANDS = [
        'greet'   => Greet::class,
        'copy'    => Copy::class,
        'fail'    => Fail::class,
        'explode' => Explode::class,
        'quiet'   => Quiet::class,
        'wait'    => Quiet::class,
        'wrap'    => Wrap::class,
    ];

    private const string HINT = 'Run "jib" to list the commands, or "jib <command> --help" to see how to use one.' . "\n";

    private string $installed;

    private string $displayErrors;

    public static function setUpBeforeClass(): void
    {
        require_once __DIR__ . '/Fixtures/shutdown_functions.php';
    }

    protected function setUp(): void
    {
        $this->displayErrors = (string) \ini_get('display_errors');
        ini_set('display_errors', '1');
        $this->installed = tempnam(sys_get_temp_dir(), 'console-');
        file_put_contents($this->installed, '{"packages":[]}');
    }

    protected function tearDown(): void
    {
        // Other test classes call Runner too, and it would see what a test left here.
        Shutdown::$error = null;
        Shutdown::$stuck = null;
        unlink($this->installed);
        ini_set('display_errors', $this->displayErrors);
    }

    /**
     * @param  list<string>               $words
     * @param  array<string, mixed>       $commands
     * @param  (Closure(): mixed)|null    $container
     * @return array{int, string, string}
     */
    private function runLine(array $words, array $commands = self::COMMANDS, ?Closure $container = null): array
    {
        $output = fopen('php://memory', 'w+');
        $errors = fopen('php://memory', 'w+');
        self::assertIsResource($output);
        self::assertIsResource($errors);
        $container ??= static fn (): never => throw new LogicException('The application must not be created.');
        $code        = new Runner('jib', new Project('/app'), $container, $commands, $output, $errors, $this->installed)->run($words);

        return [$code, (string) stream_get_contents($output, offset: 0), (string) stream_get_contents($errors, offset: 0)];
    }

    /**
     * @param  list<string>            $words
     * @return array<array-key, mixed>
     */
    private function dataOf(array $words): array
    {
        [$code, $output] = $this->runLine([...$words, '--json']);
        self::assertSame(0, $code);
        $document = json_decode($output, true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($document);
        self::assertSame(['data'], array_keys($document));
        self::assertIsArray($document['data']);

        return $document['data'];
    }

    private static function at(mixed $document, string|int ...$path): mixed
    {
        foreach ($path as $key) {
            self::assertIsArray($document);
            self::assertArrayHasKey($key, $document);
            $document = $document[$key];
        }

        return $document;
    }

    public function testCommandThatFailsWhenItGoesHasNotSucceeded(): void
    {
        [$code, $output, $errors] = $this->runLine(['unfinished', '--json'], ['unfinished' => Unfinished::class]);

        self::assertSame(1, $code);
        self::assertStringStartsWith('{"error":{"message":"It could not be finished.",', $output);
        self::assertSame(1, substr_count($output, "\n"));
        self::assertStringStartsWith("Cleaning up\nRuntimeException: It could not be finished.\n", $errors);
    }

    public function testReasonOfAFailureIsNotLostWhenTheCommandAlsoFailsWhenItGoes(): void
    {
        [$code, $output, $errors] = $this->runLine(['unfinished', 'error', '--json'], ['unfinished' => Unfinished::class]);

        self::assertSame([1, '{"error":{"message":"The disk is full."}}' . "\n"], [$code, $output]);
        self::assertStringStartsWith("The disk is full.\nCleaning up\nRuntimeException: It could not be finished.\n", $errors);

        $this->expectOutputString('Cleaning up');
        self::assertStringStartsWith("The disk is full.\nRuntimeException: ", $this->runLine(['unfinished', 'error'], ['unfinished' => Unfinished::class])[2]);
    }

    public function testWhatACommandPrintsWhenItGoesStaysOutOfTheJsonOfAnException(): void
    {
        [$code, $output, $errors] = $this->runLine(['unfinished', 'throw', '--json'], ['unfinished' => Unfinished::class]);

        self::assertSame(1, $code);
        self::assertSame([DomainException::class], array_column((array) self::at(json_decode($output, true), 'error', 'errors', 'exception'), 'class'));
        self::assertStringStartsWith("DomainException: There is no disk.\n", $errors);
        self::assertStringContainsString("\nCleaning up\nRuntimeException: It could not be finished.\n", $errors);

        $this->expectOutputString('');
        $container = static fn (): ContainerInterface => new ScriptedContainer(new Unfinished());
        $output    = $this->runLine(['answer', '--json'], ['answer' => Answer::class], $container)[1];
        self::assertSame('The container of the application returned ' . Unfinished::class . ' for ' . Answer::class . '.', self::at(json_decode($output, true), 'error', 'errors', 'exception', 0, 'message'));
    }

    public function testReasonOfAFailureIsReportedOnceAlthoughTheCommandHasClosedTheErrorOutput(): void
    {
        $output = fopen('php://memory', 'w+');
        $errors = fopen('php://memory', 'w+');
        self::assertIsResource($output);
        self::assertIsResource($errors);
        $container = static function () use ($errors): ContainerInterface {
            fclose($errors);

            return new ScriptedContainer(new Answer(CommandResult::error('The disk is full.')));
        };

        self::assertSame(1, new Runner('jib', new Project('/app'), $container, ['answer' => Answer::class], $output, $errors, $this->installed)->run(['answer', '--json']));
        self::assertSame('{"error":{"message":"The disk is full."}}' . "\n", stream_get_contents($output, offset: 0));
    }

    public function testPartsOfACommandGoBeforeTheReportAlthoughItFails(): void
    {
        [$code, $output, $errors] = $this->runLine(['unfinished', 'parts', '--json'], ['unfinished' => Unfinished::class]);
        gc_collect_cycles();

        $this->expectOutputString('');
        self::assertSame(1, $code);
        self::assertStringStartsWith('{"error":{"message":"It could not be finished.",', $output);
        self::assertStringStartsWith("Cleaning up, and a part\n", $errors);
    }

    public function testWhatACommandPrintsWhenItGoesIsMovedAlthoughSomethingElseFailsBefore(): void
    {
        $refusing = fopen('php://memory', 'r');
        $errors   = fopen('php://memory', 'w+');
        self::assertIsResource($refusing);
        self::assertIsResource($errors);

        self::assertSame(1, new Runner('jib', new Project('/app'), static fn (): never => throw new LogicException(), ['unfinished' => Unfinished::class], $refusing, $errors, $this->installed)->run(['unfinished', 'error', '--json']));
        [$code, , $more] = $this->runLine(['unfinished', 'open', '--json'], ['unfinished' => Unfinished::class]);
        gc_collect_cycles();

        $this->expectOutputString('');
        self::assertStringContainsString("Cleaning up\n", (string) stream_get_contents($errors, offset: 0));
        self::assertSame(1, $code);
        self::assertStringStartsWith("Cleaning up\n", $more);
        self::assertStringContainsString('DomainException: The buffer cannot be closed.', $more);
    }

    public function testBuffersThatAnApplicationLeavesOpenAreClosedAlthoughItFails(): void
    {
        $level     = ob_get_level();
        $container = static function (): never {
            ob_start();
            echo 'Starting';

            throw new LogicException('There is no database.');
        };

        $this->expectOutputString('Starting');
        self::assertSame(1, $this->runLine(['answer'], ['answer' => Answer::class], $container)[0]);
        self::assertSame($level, ob_get_level());
    }

    public function testReaderThatIsGoneIsNotReportedAlthoughTheCommandFailsWhenItGoes(): void
    {
        $errors = fopen('php://memory', 'w+');
        self::assertIsResource($errors);
        $this->expectOutputString('Cleaning up');

        self::assertSame(141, new Runner('jib', new Project('/app'), static fn (): never => throw new LogicException(), ['unfinished' => Unfinished::class], self::pipeWithoutReader(), $errors, $this->installed)->run(['unfinished', 'write']));
        self::assertSame('', stream_get_contents($errors, offset: 0));
    }

    public function testBufferThatCannotBeClosedIsAFailureAndNotASuccess(): void
    {
        [$code, $output, $errors] = $this->runLine(['open', 'broken', '--json'], ['open' => LeaveOpen::class]);

        $this->expectOutputString('Left open');
        self::assertSame(1, $code);
        self::assertStringStartsWith('{"error":{"message":"It cannot be closed.",', $output);
        self::assertStringStartsWith("RuntimeException: It cannot be closed.\n", $errors);
    }

    public function testBufferThatPhpKeepsOpenIsLeftToPhp(): void
    {
        $level           = ob_get_level();
        Shutdown::$stuck = $level;
        $result          = $this->runLine(['open', '--json'], ['open' => LeaveOpen::class]);
        $left            = ob_get_level();
        $printed         = ob_get_clean();

        self::assertSame([0, '{"data":null}' . "\n", ''], $result);
        self::assertSame([$level + 1, 'Left open'], [$left, $printed]);
    }

    public function testBuffersThatTheCommandLeavesOpenAreClosed(): void
    {
        $level = ob_get_level();
        $this->expectOutputString('Left open');

        self::assertSame([0, '{"data":null}' . "\n", ''], $this->runLine(['open', '--json'], ['open' => LeaveOpen::class]));
        self::assertSame($level, ob_get_level());
    }

    public function testBufferThatALoadedClassClosesDoesNotLetItsTextIntoTheJson(): void
    {
        $loader = static function (string $class): void {
            if ($class === 'App\Closing') {
                echo 'Loading';
                ob_end_flush();
            }
        };
        spl_autoload_register($loader);
        try {
            self::assertStringStartsWith("Loading\n", $this->runLine(['closing', '--', '--json'], ['closing' => 'App\Closing'])[2]);
        } finally {
            spl_autoload_unregister($loader);
        }
    }

    public function testCommandWritesToTheOutputAndSucceeds(): void
    {
        self::assertSame([0, "Hello, Ann\n", ''], $this->runLine(['greet', 'Ann']));
    }

    public function testDefaultsFillWhatIsLeftOut(): void
    {
        self::assertSame(
            ['name' => 'Ann', 'level' => null, 'greeting' => 'Hello', 'times' => 1, 'tone' => 'plain', 'loud' => false, 'tags' => [], 'project' => '/app'],
            $this->dataOf(['greet', 'Ann']),
        );
    }

    public function testValuesArriveInTheirTypes(): void
    {
        self::assertSame(
            ['name' => 'Ann', 'level' => 2, 'greeting' => 'a=b', 'times' => -3, 'tone' => 'formal', 'loud' => true, 'tags' => ['x', 'x', 'y'], 'project' => '/app'],
            $this->dataOf(['greet', '--loud', '--greeting=a=b', 'Ann', '--times', '-3', '--tone=formal', '--tag=x', '02', '--tag', 'x', '--tag=y', '--loud']),
        );
    }

    public function testListArgumentTakesTheRest(): void
    {
        self::assertSame(
            ['files' => ['a', '-', '--json', '-x', '--'], 'to' => '', 'limit' => null, 'prefix' => '', 'skip' => null],
            self::at(json_decode($this->runLine(['--json', 'copy', '--to=', 'a', '-', '--', '--json', '-x', '--'])[1], true), 'data'),
        );
    }

    public function testListArgumentTakesOnlyWhatOthersLeave(): void
    {
        [, $output] = $this->runLine(['move', '1', 'a', 'b', '--json'], ['move' => Move::class]);

        self::assertSame(['data' => ['times' => 1, 'files' => ['a', 'b']]], json_decode($output, true));
    }

    public function testArgumentThatEndsLikeAnOptionDoesNotAskForIt(): void
    {
        self::assertSame('', $this->runLine(['copy', 'a.json'])[1]);
        self::assertSame(2, $this->runLine(['copy', 'x-help'])[0]);
    }

    public function testWhatFollowsTwoHyphensDoesNotAskForJson(): void
    {
        self::assertSame('', $this->runLine(['greet', '--nope', '--', '--json'])[1]);
    }

    public function testOptionTakesTheNextWordWhateverItLooksLike(): void
    {
        self::assertSame([0, "--json, Ann\n", ''], $this->runLine(['greet', '--greeting', '--json', 'Ann']));
    }

    public function testNameCanFollowTwoHyphens(): void
    {
        self::assertSame([0, "Hello, --loud\n", ''], $this->runLine(['--', 'greet', '--loud']));
    }

    public function testNothingAfterTwoHyphensListsTheCommands(): void
    {
        self::assertSame(0, $this->runLine(['--'])[0]);
    }

    public function testSameValueTwiceIsAccepted(): void
    {
        self::assertSame(5, $this->dataOf(['greet', 'Ann', '--times=5', '--times=05'])['times']);
    }

    /**
     * @param list<string> $words
     */
    #[DataProvider('wrongLines')]
    public function testWrongLineIsReportedWithoutRunning(array $words, string $message, string $usage): void
    {
        self::assertSame([2, '', $message . "\n" . ($usage === '' ? '' : $usage . "\n") . self::HINT], $this->runLine($words));

        [$code, $output] = $this->runLine(['--json', ...$words]);
        self::assertSame(2, $code);
        self::assertSame(['error' => ['message' => $message . ($usage === '' ? '' : "\n" . $usage)]], json_decode($output, true));
    }

    /**
     * @return iterable<string, array{list<string>, string, string}>
     */
    public static function wrongLines(): iterable
    {
        $greet = 'Usage: jib greet <name> [<level>] [options]';
        $copy  = 'Usage: jib copy <files>... --to=<string> [options]';

        yield 'unknown command' => [['nope'], 'There is no command "nope".', ''];
        yield 'mistyped command' => [['greeet'], 'There is no command "greeet". Did you mean "greet"?', ''];
        yield 'several close commands' => [['fait'], 'There is no command "fait". Did you mean "fail" or "wait"?', ''];
        yield 'option before the command' => [['--loud', 'greet'], 'There is no option "--loud".', ''];
        yield 'unknown option' => [['greet', 'Ann', '--nope'], 'There is no option "--nope".', $greet];
        yield 'mistyped option' => [['greet', 'Ann', '--time=2'], 'There is no option "--time". Did you mean "--times"?', $greet];
        yield 'mistyped global option' => [['--jsn'], 'There is no option "--jsn". Did you mean "--json"?', ''];
        yield 'short option' => [['greet', '-x', 'Ann'], 'There is no option "-x". Options start with two hyphens. Write an argument that starts with a hyphen after "--".', $greet];
        yield 'missing argument' => [['greet'], 'The argument "name" is missing.', $greet];
        yield 'missing list' => [['copy', '--to=x'], 'The argument "files" is missing.', $copy];
        yield 'missing option' => [['copy', 'a'], 'The option "--to" is missing.', $copy];
        yield 'argument too many' => [['greet', 'Ann', '1', 'Bob'], 'There is one argument too many: "Bob".', $greet];
        yield 'missing value' => [['greet', 'Ann', '--times'], 'The option "--times" needs a value.', $greet];
        yield 'value for a flag' => [['greet', 'Ann', '--loud=1'], 'The option "--loud" takes no value.', $greet];
        yield 'value for a global option' => [['greet', 'Ann', '--help=1'], 'The option "--help" takes no value.', $greet];
        yield 'not an integer' => [['greet', 'Ann', '--times=+5'], 'The option "--times" must be an integer, got "+5".', $greet];
        yield 'integer with a line feed' => [['greet', 'Ann', "--times=5\n"], "The option \"--times\" must be an integer, got \"5\n\".", $greet];
        yield 'integer out of range' => [['greet', 'Ann', '--times=9223372036854775808'], 'The option "--times" must be an integer, got "9223372036854775808".', $greet];
        yield 'not a case' => [['greet', 'Ann', '--tone=Plain'], 'The option "--tone" must be one of plain, formal, got "Plain".', $greet];
        yield 'not a case of integers' => [['greet', 'Ann', '3'], 'The argument "level" must be one of 1, 2, got "3".', $greet];
        yield 'text for a case of integers' => [['greet', 'Ann', 'x'], 'The argument "level" must be one of 1, 2, got "x".', $greet];
        yield 'different values' => [['greet', 'Ann', '--times=5', '--times=6'], 'The option "--times" is given twice with different values.', $greet];
        yield 'contradicting colors' => [['--color', '--no-color'], 'The options "--color" and "--no-color" contradict each other.', ''];
        yield 'contradicting colors of a command' => [['greet', 'Ann', '--color', '--no-color'], 'The options "--color" and "--no-color" contradict each other.', $greet];
    }

    public function testColorsBeforeTheNameCountTogetherWithThoseAfterIt(): void
    {
        self::assertSame(2, $this->runLine(['--color', 'greet', 'Ann', '--no-color'])[0]);
    }

    /**
     * @param list<string> $words
     */
    #[DataProvider('integers')]
    public function testIntegersAreReadLikeInTheFramework(array $words, int $expected): void
    {
        self::assertSame($expected, $this->dataOf(['greet', 'Ann', ...$words])['times']);
    }

    /**
     * @return iterable<string, array{list<string>, int}>
     */
    public static function integers(): iterable
    {
        yield 'leading zeros' => [['--times=007'], 7];
        yield 'zero' => [['--times=000'], 0];
        yield 'negative zero' => [['--times=-0'], 0];
        yield 'largest' => [['--times=9223372036854775807'], PHP_INT_MAX];
        yield 'smallest' => [['--times=-9223372036854775808'], PHP_INT_MIN];
    }

    public function testFailureOfACommandIsWrittenToTheErrorOutput(): void
    {
        self::assertSame([1, "Trying.\n", "The file already exists.\n"], $this->runLine(['fail']));
    }

    public function testJsonMovesTheLinesToTheErrorOutput(): void
    {
        self::assertSame(
            [1, '{"error":{"message":"The file already exists.","errors":{"path":"app\/User.php"}}}' . "\n", "Trying.\nThe file already exists.\n"],
            $this->runLine(['fail', '--json']),
        );
    }

    public function testJsonHasNullWithoutData(): void
    {
        self::assertSame([0, '{"data":null}' . "\n", ''], $this->runLine(['quiet', '--json']));
        self::assertSame([0, '', ''], $this->runLine(['quiet']));
    }

    public function testExceptionIsShownWithItsCauseAndWithoutValuesOfArguments(): void
    {
        [$code, $output, $errors] = $this->runLine(['explode']);

        self::assertSame(1, $code);
        self::assertSame('', $output);
        $file = __DIR__ . \DIRECTORY_SEPARATOR . 'Fixtures' . \DIRECTORY_SEPARATOR . 'Explode.php';
        self::assertStringStartsWith(
            "RuntimeException: It broke.\n  " . $file . ":22\n  " . $file . ':17 ' . Explode::class . "->withCause()\n",
            $errors,
        );
        self::assertStringContainsString(' ' . Explode::class . "->run()\n", $errors);
        self::assertStringContainsString("\nCaused by InvalidArgumentException: The cause.\n  " . $file . ":22\n", $errors);
        self::assertStringNotContainsString('hunter2', $errors);
    }

    public function testExceptionIsPartOfTheJsonError(): void
    {
        [$code, $output, $errors] = $this->runLine(['--json', 'explode']);

        self::assertSame(1, $code);
        $document = json_decode($output, true);
        $file     = __DIR__ . \DIRECTORY_SEPARATOR . 'Fixtures' . \DIRECTORY_SEPARATOR . 'Explode.php';
        self::assertSame('It broke.', self::at($document, 'error', 'message'));
        $exceptions = self::at($document, 'error', 'errors', 'exception');
        self::assertIsArray($exceptions);
        self::assertCount(2, $exceptions);
        self::assertSame('RuntimeException', self::at($exceptions, 0, 'class'));
        self::assertSame('It broke.', self::at($exceptions, 0, 'message'));
        self::assertSame($file . ':22', self::at($exceptions, 0, 'file'));
        self::assertSame($file . ':17 ' . Explode::class . '->withCause()', self::at($exceptions, 0, 'trace', 0));
        self::assertSame('The cause.', self::at($exceptions, 1, 'message'));
        self::assertStringNotContainsString('hunter2', $output);
        self::assertStringStartsWith("RuntimeException: It broke.\n", $errors);
    }

    public function testExceptionWithoutAMessageIsNamedByItsClass(): void
    {
        [, $output] = $this->runLine(['answer', '--json'], ['answer' => Answer::class], static fn (): never => throw new RuntimeException());

        self::assertStringStartsWith('{"error":{"message":"RuntimeException","errors":{"exception":[', $output);
    }

    public function testDataThatIsNotUtf8IsAnError(): void
    {
        [$code, $output] = $this->answer(CommandResult::success(["\xff"]));

        self::assertSame(1, $code);
        self::assertStringStartsWith('{"error":{"message":"Malformed UTF-8 characters', $output);
    }

    public function testMessageThatIsNotUtf8IsRepaired(): void
    {
        self::assertSame([1, '{"error":{"message":"a\ufffdb"}}' . "\n", "a\\xFFb\n"], $this->answer(CommandResult::error("a\xffb")));
    }

    public function testJsonKeepsEveryCharacter(): void
    {
        $data = ['text' => "a\x7f\e\n\u{200B}\u{65E5}\\u007f", 'float' => 1.0];

        [$code, $output] = $this->answer(CommandResult::success($data));

        self::assertSame(0, $code);
        self::assertSame(['data' => $data], json_decode($output, true));
        self::assertSame(1, preg_match('/\A[\x20-\x7e]+\n\z/', $output));
        self::assertSame('{"data":["<"]}' . "\n", $this->answer(CommandResult::success(['<']))[1]);
    }

    public function testFloatOfAFailureKeepsItsType(): void
    {
        self::assertSame('{"error":{"message":"No.","errors":{"at":1.0}}}' . "\n", $this->answer(CommandResult::error('No.', ['at' => 1.0]))[1]);
    }

    /**
     * @return array{int, string, string}
     */
    private function answer(CommandResult $result): array
    {
        return $this->runLine(['answer', '--json'], ['answer' => Answer::class], static fn (): ContainerInterface => new ScriptedContainer(new Answer($result)));
    }

    public function testCommandWithAConstructorComesFromTheContainer(): void
    {
        $container = new ScriptedContainer(new Answer(CommandResult::success()));

        self::assertSame([0, '', ''], $this->runLine(['answer'], ['answer' => Answer::class], static fn (): ContainerInterface => $container));
        self::assertSame([Answer::class], $container->asked);
    }

    public function testContainerThatReturnsSomethingElseIsAnError(): void
    {
        [$code, , $errors] = $this->runLine(['answer'], ['answer' => Answer::class], static fn (): ContainerInterface => new ScriptedContainer(new Quiet()));

        self::assertSame(1, $code);
        self::assertStringStartsWith('LogicException: The container of the application returned ' . Quiet::class . ' for ' . Answer::class . ".\n", $errors);
    }

    public function testApplicationWithoutAContainerIsAnError(): void
    {
        [$code, , $errors] = $this->runLine(['answer'], ['answer' => Answer::class], static fn (): int => 1);

        self::assertSame(1, $code);
        self::assertStringStartsWith('LogicException: The function that creates the application must return a ' . ContainerInterface::class . ", got int.\n", $errors);
    }

    public function testLineIsCheckedBeforeTheApplicationIsCreated(): void
    {
        [$code, , $errors] = $this->runLine(['answer', 'x'], ['answer' => Answer::class]);

        self::assertSame(2, $code);
        self::assertStringStartsWith('There is one argument too many: "x".', $errors);
    }

    public function testHelpShowsArgumentsAndOptions(): void
    {
        $expected = <<<'TEXT'
            Greet somebody

            Usage: jib greet <name> [<level>] [options]

            Argument  Description
            name      Who to greet
            level     How loud (one of 1, 2)

            Option               Description
            --greeting=<string>  What to say (default: Hello)
            --times=<int>        How often (default: 1)
            --tone=<string>      How to say it (one of plain, formal; default: plain)
            --loud               Say it loud
            --tag=<string>...    Tag to add
            --help               Show how to use the command
            --json               Print the result as JSON and everything else to the error output
            --color              Use colors
            --no-color           Do not use colors

            TEXT;

        self::assertSame([0, $expected, ''], $this->runLine(['greet', '--help']));
        self::assertSame([0, $expected, ''], $this->runLine(['--help', 'greet']));
        self::assertSame([0, $expected, ''], $this->runLine(['greet', 'Ann', '--help']));
        self::assertSame([0, $expected, ''], $this->runLine(['greet', '--nope', '--help']));
    }

    public function testHelpOfACommandWithoutArgumentsHasNoTableForThem(): void
    {
        self::assertStringStartsWith("Say nothing\n\nUsage: jib quiet [options]\n\nOption      Description\n--help ", $this->runLine(['quiet', '--help'])[1]);
    }

    public function testHelpShowsAnEmptyDefault(): void
    {
        self::assertStringContainsString('--prefix=<string>   Put before the names (default: "")' . "\n", $this->runLine(['copy', '--help'])[1]);
    }

    public function testHelpShowsTheDefaultOfAListAndTheTypeOfAnEnum(): void
    {
        $output = $this->runLine(['pick', '--help'], ['pick' => Pick::class])[1];

        self::assertStringContainsString("\n--tag=<string>...   Tag (default: a, b)\n--level=<int>       Level (one of 1, 2; default: 1)\n--size=<string>...  Size\n", $output);
    }

    public function testHelpWithJsonIsNotStoppedByADefaultThatJsonCannotHold(): void
    {
        [$code, $output] = $this->runLine(['pick', '--help', '--json'], ['pick' => Pick::class]);
        $document        = json_decode($output, true);

        self::assertSame(0, $code);
        self::assertSame(['a', null, 'b', 0], self::at($document, 'data', 'options', 0, 'default'));
        self::assertSame([1, 2], self::at($document, 'data', 'options', 2, 'default'));
    }

    public function testCommandOfAnApplicationThatShowsErrorsStillWritesThemToTheErrorOutput(): void
    {
        [, $output, $errors] = $this->runLine(['pick'], ['pick' => Pick::class]);

        self::assertSame('', $output);
        self::assertStringStartsWith("RuntimeException: stderr\n", $errors);
    }

    public function testAnonymousClassIsShownWithoutItsFile(): void
    {
        $errors = $this->runLine(['pick'], ['pick' => Pick::class])[2];

        self::assertStringContainsString(' class@anonymous->warn()' . "\n", $errors);
        self::assertMatchesRegularExpression('/ class@anonymous::\{closure:class@anonymous::warn\(\):\d+\}\(\)\n/', $errors);
    }

    public function testHelpWithJsonDescribesTheParameters(): void
    {
        [$code, $output, $errors] = $this->runLine(['greet', '--help', '--json']);

        self::assertSame(0, $code);
        self::assertStringStartsWith("Greet somebody\n", $errors);
        self::assertSame(['data' => [
            'name'        => 'greet',
            'description' => 'Greet somebody',
            'arguments'   => [
                ['name' => 'name', 'description' => 'Who to greet', 'type' => 'string', 'required' => true],
                ['name' => 'level', 'description' => 'How loud', 'type' => 'enum', 'required' => false, 'values' => [1, 2], 'default' => null],
            ],
            'options'     => [
                ['name' => 'greeting', 'description' => 'What to say', 'type' => 'string', 'required' => false, 'default' => 'Hello'],
                ['name' => 'times', 'description' => 'How often', 'type' => 'int', 'required' => false, 'default' => 1],
                ['name' => 'tone', 'description' => 'How to say it', 'type' => 'enum', 'required' => false, 'values' => ['plain', 'formal'], 'default' => 'plain'],
                ['name' => 'loud', 'description' => 'Say it loud', 'type' => 'bool', 'required' => false, 'default' => false],
                ['name' => 'tag', 'description' => 'Tag to add', 'type' => 'list', 'required' => false, 'default' => []],
            ],
        ]], json_decode($output, true));
    }

    public function testListShowsTheCommandsByName(): void
    {
        $expected = <<<'TEXT'
            Usage: jib <command> [arguments] [options]

            Command  Description
            fail     Fail
            greet    Greet somebody

            Option      Description
            --help      Show how to use the command
            --json      Print the result as JSON and everything else to the error output
            --color     Use colors
            --no-color  Do not use colors

            TEXT;
        $commands = ['greet' => Greet::class, 'fail' => Fail::class];

        self::assertSame([0, $expected, ''], $this->runLine([], $commands));
        self::assertSame([0, $expected, ''], $this->runLine(['--help'], $commands));
    }

    public function testListWithoutCommandsSaysSo(): void
    {
        self::assertStringStartsWith("Usage: jib <command> [arguments] [options]\n\nThere are no commands.\n\nOption ", $this->runLine([], [])[1]);
    }

    public function testListKeepsWorkingWithBrokenCommands(): void
    {
        file_put_contents($this->installed, '{"packages":[{"name":"acme/tools","extra":{"sloop":{"jib":{"quiet":"Acme\\\\Quiet"}}}},{"name":"acme/odd","extra":{"sloop":1}}]}');
        $commands = ['quiet' => Quiet::class, 'gone' => 'App\Gone', 'fail' => Fail::class];

        [$code, $output, $errors] = $this->runLine(['--json'], $commands);

        self::assertSame(0, $code);
        self::assertSame(['data' => [
            'commands' => [['name' => 'fail', 'description' => 'Fail']],
            'broken'   => [
                ['name' => null, 'source' => 'acme/odd', 'reason' => 'Its extra.sloop must be a table, got int.'],
                ['name' => 'quiet', 'source' => 'acme/tools and the jib file', 'reason' => 'It is registered more than once: by acme/tools and by the jib file. Register one of the classes under another name in the jib file.'],
                ['name' => 'gone', 'source' => 'the jib file', 'reason' => 'There is no class App\Gone.'],
            ],
        ]], json_decode($output, true));
        self::assertStringEndsWith(
            "The commands of acme/odd cannot run. Its extra.sloop must be a table, got int.\n"
            . 'The command "quiet" of acme/tools and the jib file cannot run. It is registered more than once: by acme/tools and by the jib file. Register one of the classes under another name in the jib file.' . "\n"
            . "The command \"gone\" of the jib file cannot run. There is no class App\\Gone.\n",
            $errors,
        );
    }

    public function testBrokenCommandIsAFailureAndNotAWrongLine(): void
    {
        self::assertSame(
            [1, '', "The command \"gone\" of the jib file cannot run. There is no class App\\Gone.\n"],
            $this->runLine(['gone'], ['gone' => 'App\Gone']),
        );
    }

    public function testUnreadableInstalledPackagesAreAFailure(): void
    {
        file_put_contents($this->installed, '[]');

        [$code, , $errors] = $this->runLine(['quiet']);

        self::assertSame(1, $code);
        self::assertStringStartsWith('RuntimeException: There is no list of packages in ', $errors);
    }

    public function testColorsCanBeAskedFor(): void
    {
        self::assertSame("Trying.\n", $this->runLine(['fail', '--color'])[1]);
        self::assertSame("\e[31mThe file already exists.\e[0m\n", $this->runLine(['fail', '--color'])[2]);
        self::assertSame("The file already exists.\n", $this->runLine(['fail', '--no-color'])[2]);
        self::assertStringContainsString("\e[1mCommand\e[0m", $this->runLine(['--color'])[1]);
        self::assertStringStartsWith("\e[31mRuntimeException: It broke.\e[0m\n", $this->runLine(['explode', '--color'])[2]);
    }

    public function testFatalErrorIsAnsweredWithJson(): void
    {
        $output = fopen('php://memory', 'w+');
        $errors = fopen('php://memory', 'w+');
        self::assertIsResource($output);
        self::assertIsResource($errors);
        /**
         * @var ArrayObject<string, mixed> $seen
         */
        $seen           = new ArrayObject();
        $container      = static function () use ($seen, $output): ContainerInterface {
            self::assertInstanceOf(Runner::class, $seen['runner']);
            self::assertSame(1, $seen['runner']->fatal(['type' => E_ERROR, 'message' => "Out of memory\nStack trace"], 1));
            $seen['answer'] = stream_get_contents($output, offset: 0);

            return new ScriptedContainer(new Answer(CommandResult::success()));
        };
        $runner         = new Runner('jib', new Project('/app'), $container, ['answer' => Answer::class], $output, $errors, $this->installed);
        $seen['runner'] = $runner;
        $runner->run(['answer', '--json']);

        self::assertSame('{"error":{"message":"Out of memory"}}' . "\n", $seen['answer']);
        self::assertSame('', stream_get_contents($errors, offset: 0));
    }

    public function testOutputThatRefusesTheTextIsReportedOnTheErrorOutput(): void
    {
        $refusing = fopen('php://memory', 'r');
        $errors   = fopen('php://memory', 'w+');
        self::assertIsResource($refusing);
        self::assertIsResource($errors);

        self::assertSame(1, $this->greetOn($refusing, $errors));
        self::assertStringStartsWith(WriteException::class . ': Could not write to the output', (string) stream_get_contents($errors, offset: 0));
        self::assertSame(1, $this->greetOn($refusing, $refusing));
    }

    public function testOutputThatTheApplicationClosedIsAFailure(): void
    {
        $output = fopen('php://memory', 'w+');
        $errors = fopen('php://memory', 'w+');
        self::assertIsResource($output);
        self::assertIsResource($errors);
        $container = static function () use ($output): ContainerInterface {
            fclose($output);

            return new ScriptedContainer(new Answer(CommandResult::success()));
        };

        self::assertSame(1, new Runner('jib', new Project('/app'), $container, ['answer' => Answer::class], $output, $errors, $this->installed)->run(['answer', '--json']));
        self::assertStringContainsString('stream', (string) stream_get_contents($errors, offset: 0));
    }

    public function testReaderThatIsGoneIsNotReported(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            self::markTestSkipped('A socket of Windows reports another error than a pipe.');
        }
        $pair   = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
        $errors = fopen('php://memory', 'w+');
        self::assertIsArray($pair);
        self::assertIsResource($errors);
        fclose($pair[1]);

        self::assertSame(141, $this->greetOn($pair[0], $errors));
        self::assertSame(141, $this->greetOn(self::pipeWithoutReader(), $errors, ['wrap']));
        self::assertSame('', stream_get_contents($errors, offset: 0));
    }

    /**
     * @param resource     $output
     * @param resource     $errors
     * @param list<string> $words
     */
    private function greetOn(mixed $output, mixed $errors, array $words = ['greet', 'Ann']): int
    {
        return new Runner('jib', new Project('/app'), static fn (): never => throw new LogicException(), self::COMMANDS, $output, $errors, $this->installed)->run($words);
    }

    /**
     * @return resource
     */
    private static function pipeWithoutReader(): mixed
    {
        if (PHP_OS_FAMILY === 'Windows') {
            self::markTestSkipped('A socket of Windows reports another error than a pipe.');
        }
        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
        self::assertIsArray($pair);
        fclose($pair[1]);

        return $pair[0];
    }

    public function testReaderOfTheJsonThatIsGoneIsNotReported(): void
    {
        $errors = fopen('php://memory', 'w+');
        self::assertIsResource($errors);

        self::assertSame(141, $this->greetOn(self::pipeWithoutReader(), $errors, ['quiet', '--json']));
        self::assertSame(141, $this->greetOn(self::pipeWithoutReader(), $errors, ['nope', '--json']));
        self::assertSame('', stream_get_contents($errors, offset: 0));
    }

    public function testJsonDoesNotDependOnTheErrorOutput(): void
    {
        $output = fopen('php://memory', 'w+');
        self::assertIsResource($output);

        self::assertSame(2, $this->greetOn($output, self::pipeWithoutReader(), ['nope', '--json']));
        self::assertSame('{"error":{"message":"There is no command \\"nope\\"."}}' . "\n", stream_get_contents($output, offset: 0));

        $output = fopen('php://memory', 'w+');
        self::assertIsResource($output);
        self::assertSame(1, $this->greetOn($output, self::pipeWithoutReader(), ['greet', 'Ann', '--json']));
        self::assertStringStartsWith('{"error":{"message":"Could not write to the output', (string) stream_get_contents($output, offset: 0));

        $output = fopen('php://memory', 'w+');
        self::assertIsResource($output);
        self::assertSame(1, $this->greetOn($output, self::pipeWithoutReader(), ['greet', '--help', '--json']));
        self::assertStringStartsWith('{"error":', (string) stream_get_contents($output, offset: 0));
    }

    public function testPipeOfTheCommandIsNotTheOutputOfTheProcess(): void
    {
        $pipe      = self::pipeWithoutReader();
        $container = static function () use ($pipe): never {
            new Output($pipe)->line('x');

            throw new LogicException('The pipe must not take the line.');
        };

        [$code, $output, $errors] = $this->runLine(['answer', '--json'], ['answer' => Answer::class], $container);
        self::assertSame(1, $code);
        self::assertStringStartsWith('{"error":{"message":"Could not write to the output', $output);
        self::assertStringStartsWith(WriteException::class . ': ', $errors);

        [$code, $output, $errors] = $this->runLine(['answer'], ['answer' => Answer::class], $container);
        self::assertSame([1, "\n"], [$code, $output]);
        self::assertStringStartsWith(WriteException::class . ': ', $errors);

        // The output of the process fails too, but not because nobody reads it.
        $refusing = fopen('php://memory', 'r');
        self::assertIsResource($refusing);
        $reasons = fopen('php://memory', 'w+');
        self::assertIsResource($reasons);
        self::assertSame(1, new Runner('jib', new Project('/app'), $container, ['answer' => Answer::class], $refusing, $reasons, $this->installed)->run(['answer']));
        self::assertStringStartsWith(WriteException::class . ': ', (string) stream_get_contents($reasons, offset: 0));
    }

    public function testJsonThatCannotBeWrittenIsNotFollowedByAnother(): void
    {
        $refusing = fopen('php://memory', 'r');
        $errors   = fopen('php://memory', 'w+');
        self::assertIsResource($refusing);
        self::assertIsResource($errors);

        self::assertSame(1, $this->greetOn($refusing, $errors, ['quiet', '--json']));
        $written = (string) stream_get_contents($errors, offset: 0);
        self::assertStringStartsWith(WriteException::class . ': ', $written);
        self::assertSame(1, substr_count($written, 'Could not write to the output'));
    }

    public function testErrorWhoseJsonCannotBeWrittenIsAFailure(): void
    {
        $refusing = fopen('php://memory', 'r');
        $errors   = fopen('php://memory', 'w+');
        self::assertIsResource($refusing);
        self::assertIsResource($errors);

        self::assertSame(1, $this->greetOn($refusing, $errors, ['nope', '--json']));
        self::assertStringStartsWith('Could not write to the output', (string) stream_get_contents($errors, offset: 0));
    }

    /**
     * @param Closure(): void $start
     */
    #[DataProvider('noisyStarts')]
    public function testWhatTheApplicationPrintsWhileItStartsGoesToTheErrorOutput(Closure $start, string $moved): void
    {
        $level     = ob_get_level();
        $container = static function () use ($start): ContainerInterface {
            $start();

            return new ScriptedContainer(new Answer(CommandResult::success()));
        };

        self::assertSame([0, '{"data":null}' . "\n", $moved], $this->runLine(['answer', '--json'], ['answer' => Answer::class], $container));
        self::assertSame($level, ob_get_level());
    }

    /**
     * @return iterable<string, array{Closure(): void, string}>
     */
    public static function noisyStarts(): iterable
    {
        yield 'text' => [static function (): void {
            echo "\nOne\nTwo\n";
        }, "One\nTwo\n"];
        yield 'nothing but empty lines' => [static function (): void {
            echo "\n";
        }, ''];
        yield 'more than is kept' => [static function (): void {
            echo str_repeat('x', 65_536);
            echo 'y';
        }, str_repeat('x', 65_536) . "\ny\n"];
        yield 'buffers left open' => [static function (): void {
            ob_start();
            echo 'One';
            ob_start();
            echo 'Two';
        }, "OneTwo\n"];
        yield 'buffer closed' => [static function (): void {
            echo 'One';
            ob_end_flush();
        }, "One\n"];
    }

    public function testWhatIsPrintedWhileTheDataIsEncodedGoesToTheErrorOutput(): void
    {
        $data = new class () implements JsonSerializable {
            public function jsonSerialize(): string
            {
                echo 'Encoding';

                return 'data';
            }
        };

        self::assertSame([0, '{"data":["data"]}' . "\n", "Encoding\n"], $this->answer(CommandResult::success([$data])));
    }

    public function testWhatTheApplicationPrintsWhileItStartsStaysWithoutJson(): void
    {
        $level     = ob_get_level();
        $container = static function () use ($level): ContainerInterface {
            // Shown at once, before what the command says.
            self::assertSame($level, ob_get_level());
            echo 'Starting';

            return new ScriptedContainer(new Answer(CommandResult::success()));
        };

        $this->expectOutputString('Starting');
        self::assertSame([0, '', ''], $this->runLine(['answer'], ['answer' => Answer::class], $container));
    }

    public function testWhatIsPrintedStaysIfTheFlagForJsonIsTheValueOfAnOption(): void
    {
        $this->expectOutputString(str_repeat('Starting', 10_000));
        self::assertSame([0, '', ''], $this->runLine(['chatty', '--to', '--json'], ['chatty' => Chatty::class]));
    }

    public function testOnlyALongTextIsMovedBeforeItIsKnownWhatTheFlagForJsonIs(): void
    {
        $long   = str_repeat('x', 70_000);
        $loader = static function (string $class) use ($long): void {
            echo match ($class) {
                'App\Short' => 'Loading',
                'App\Long'  => $long,
                default     => '',
            };
        };
        spl_autoload_register($loader);
        try {
            $this->expectOutputString('Loading');
            [, $output, $errors] = $this->runLine(['short', '--', '--json'], ['short' => 'App\Short']);
            self::assertSame('', $output);
            self::assertStringStartsWith('The command "short" of the jib file cannot run.', $errors);
            self::assertStringStartsWith($long . "\n", $this->runLine(['long', '--', '--json'], ['long' => 'App\Long'])[2]);
        } finally {
            spl_autoload_unregister($loader);
        }
    }

    public function testErrorOutputThatTheApplicationClosedDoesNotStopTheReport(): void
    {
        $output = fopen('php://memory', 'w+');
        $errors = fopen('php://memory', 'w+');
        self::assertIsResource($output);
        self::assertIsResource($errors);
        $container = static function () use ($errors): ContainerInterface {
            fclose($errors);
            echo 'Nobody can read this.';

            return new ScriptedContainer(new Answer(CommandResult::error('No.')));
        };

        self::assertSame(1, new Runner('jib', new Project('/app'), $container, ['answer' => Answer::class], $output, $errors, $this->installed)->run(['answer', '--json']));
        self::assertSame('{"error":{"message":"No."}}' . "\n", stream_get_contents($output, offset: 0));
    }

    public function testDetailsThatJsonCannotHoldDoNotHideTheMessage(): void
    {
        self::assertSame(
            [1, '{"error":{"message":"Out of range."}}' . "\n", "Out of range.\nThe details of the error cannot be encoded as JSON: Inf and NaN cannot be JSON encoded\n"],
            $this->answer(CommandResult::error('Out of range.', ['ratio' => INF])),
        );

        $throwing = new class () implements JsonSerializable {
            public function jsonSerialize(): never
            {
                throw new LogicException('No details.');
            }
        };
        self::assertSame(
            [1, '{"error":{"message":"Out of range."}}' . "\n", "Out of range.\nThe details of the error cannot be encoded as JSON: No details.\n"],
            $this->answer(CommandResult::error('Out of range.', [$throwing])),
        );
    }

    public function testListIsNotStoppedByTextThatIsNotUtf8(): void
    {
        [$code, $output] = $this->runLine(['--json'], ["x\xE9" => Quiet::class, 'quiet' => Quiet::class]);

        self::assertSame(0, $code);
        self::assertStringStartsWith('{"data":{"commands":[{"name":"quiet","description":"Say nothing"}],"broken":[{"name":"x\ufffd",', $output);
    }

    public function testValueOfAnOptionDoesNotDecideHowAnErrorIsReported(): void
    {
        self::assertStringStartsWith('{"error":', $this->runLine(['greet', '--greeting', '--', '--json', '--nope'])[1]);
        self::assertSame('', $this->runLine(['greet', '--greeting', '--json', '--nope'])[1]);
        self::assertSame(2, $this->runLine(['greet', '--greeting', '--help', '--nope'])[0]);
        self::assertStringStartsWith('{"error":', $this->runLine(['greet', '--loud', '--json', '--nope'])[1]);
        self::assertStringStartsWith('{"error":', $this->runLine(['greet', '--greeting=x', '--json', '--nope'])[1]);
        self::assertStringStartsWith('{"error":', $this->runLine(['greet', '--greeting', 'x', '--json', '--nope'])[1]);
    }

    public function testFatalErrorIsKnownAlthoughAnotherErrorFollowed(): void
    {
        $output = fopen('php://memory', 'w+');
        self::assertIsResource($output);
        /**
         * @var ArrayObject<string, Runner> $made
         */
        $made           = new ArrayObject();
        $container      = static function () use ($made): never {
            self::assertSame(1, $made['runner']?->fatal(['type' => E_WARNING, 'message' => 'Of the application'], 0));

            throw new LogicException();
        };
        $made['runner'] = new Runner('jib', new Project('/app'), $container, ['answer' => Answer::class], $output, $output, $this->installed);
        $made['runner']->run(['answer', '--json']);

        self::assertStringStartsWith('{"error":{"message":"A fatal error of PHP ended the command."}}' . "\n", (string) stream_get_contents($output, offset: 0));
    }

    public function testTextThatTheOutputDoesNotTakeOnlyMeansThatTheReaderIsGoneIfItIs(): void
    {
        $full = fopen('php://memory', 'r');
        self::assertIsResource($full);

        $reason = "Could not write to the output.\n";
        self::assertSame([141, 1, 1, ''], $this->afterAFailedEcho(self::pipeWithoutReader()));
        self::assertSame([1, 1, 1, $reason], $this->afterAFailedEcho($full));
        $output = fopen('php://memory', 'w+');
        self::assertIsResource($output);
        self::assertSame([1, 1, 1, $reason], $this->afterAFailedEcho($output, '--json'));
        self::assertSame('{"error":{"message":"Could not write to the output."}}', trim((string) stream_get_contents($output, offset: 0), "\n"));
    }

    /**
     * @param  resource              $output
     * @return list<int|string|null>
     */
    private function afterAFailedEcho(mixed $output, string ...$words): array
    {
        /**
         * @var ArrayObject<string, Runner> $made
         */
        $made = new ArrayObject();
        /**
         * @var ArrayObject<int, int|string|null> $seen
         */
        $seen   = new ArrayObject();
        $errors = fopen('php://memory', 'w+');
        self::assertIsResource($errors);
        $container      = static function () use ($made, $seen, $errors): never {
            $seen->exchangeArray([
                $made['runner']?->fatal(null, 1),
                $made['runner']?->fatal(null, 0),
                $made['runner']?->fatal(['type' => E_ERROR, 'message' => 'Out of memory'], 1),
                (string) stream_get_contents($errors, offset: 0),
            ]);

            throw new LogicException();
        };
        $made['runner'] = new Runner('jib', new Project('/app'), $container, ['answer' => Answer::class], $output, $errors, $this->installed);
        $made['runner']->run(['answer', ...array_values($words)]);

        return array_values($seen->getArrayCopy());
    }

    public function testErrorThatDidNotEndPhpIsNotAFailure(): void
    {
        $output = fopen('php://memory', 'w+');
        self::assertIsResource($output);
        $runner = new Runner('jib', new Project('/app'), static fn (): never => throw new LogicException(), self::COMMANDS, $output, $output, $this->installed);

        // What opcache_compile_file() leaves when it cannot compile a file.
        $error           = ['type' => E_COMPILE_ERROR, 'message' => 'Cannot redeclare function run()', 'file' => '/app/run.php', 'line' => 3];
        Shutdown::$error = $error + ['trace' => []];
        self::assertSame(0, $runner->run(['quiet']));

        self::assertNull($runner->fatal($error, 0));
        self::assertSame(1, $runner->fatal(['line' => 4] + $error, 0));
    }

    public function testFatalErrorIsAnsweredOnceWithJson(): void
    {
        $output = fopen('php://memory', 'w+');
        $errors = fopen('php://memory', 'w+');
        self::assertIsResource($output);
        self::assertIsResource($errors);
        $runner = new Runner('jib', new Project('/app'), static fn (): never => throw new LogicException(), self::COMMANDS, $output, $errors, $this->installed);

        self::assertNull($runner->fatal(null, 0));
        self::assertSame(1, $runner->fatal(['type' => E_ERROR, 'message' => 'Too early to know about JSON'], 0));
        self::assertSame('', stream_get_contents($output, offset: 0));

        $runner->run(['quiet', '--json']);
        self::assertSame(1, $runner->fatal(['type' => E_ERROR, 'message' => 'Too late'], 0));
        self::assertNull($runner->fatal(['type' => E_USER_WARNING, 'message' => 'Not fatal'], 0));
        self::assertNull($runner->fatal(null, 1));
        self::assertSame('{"data":null}' . "\n", stream_get_contents($output, offset: 0));
        self::assertSame('', stream_get_contents($errors, offset: 0));
    }
}
