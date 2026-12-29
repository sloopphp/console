<?php

declare(strict_types=1);

namespace Sloop\Console\Tests;

use ArrayObject;
use Closure;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use RuntimeException;
use Sloop\Console\CommandResult;
use Sloop\Console\Project;
use Sloop\Console\Runner;
use Sloop\Console\Tests\Fixtures\Answer;
use Sloop\Console\Tests\Fixtures\Copy;
use Sloop\Console\Tests\Fixtures\Explode;
use Sloop\Console\Tests\Fixtures\Fail;
use Sloop\Console\Tests\Fixtures\Greet;
use Sloop\Console\Tests\Fixtures\Move;
use Sloop\Console\Tests\Fixtures\Quiet;
use Sloop\Console\Tests\Fixtures\ScriptedContainer;

final class RunnerTest extends TestCase
{
    private const array COMMANDS = [
        'greet'   => Greet::class,
        'copy'    => Copy::class,
        'fail'    => Fail::class,
        'explode' => Explode::class,
        'quiet'   => Quiet::class,
        'wait'    => Quiet::class,
    ];

    private const string HINT = 'Run "jib" to list the commands, or "jib <command> --help" to see how to use one.' . "\n";

    private string $installed;

    protected function setUp(): void
    {
        $this->installed = tempnam(sys_get_temp_dir(), 'console-');
        file_put_contents($this->installed, '{"packages":[]}');
    }

    protected function tearDown(): void
    {
        unlink($this->installed);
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
                ['name' => 'level', 'description' => 'How loud', 'type' => 'enum', 'required' => false, 'values' => ['1', '2'], 'default' => null],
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
            self::assertTrue($seen['runner']->fatal(['type' => E_ERROR, 'message' => "Out of memory\nStack trace"]));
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
        self::assertMatchesRegularExpression('/\A[^\n]+\n\z/', (string) stream_get_contents($errors, offset: 0));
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
        self::assertSame('', stream_get_contents($errors, offset: 0));
    }

    /**
     * @param resource $output
     * @param resource $errors
     */
    private function greetOn(mixed $output, mixed $errors): int
    {
        return new Runner('jib', new Project('/app'), static fn (): never => throw new LogicException(), self::COMMANDS, $output, $errors, $this->installed)->run(['greet', 'Ann']);
    }

    public function testFatalErrorIsAnsweredOnceWithJson(): void
    {
        $output = fopen('php://memory', 'w+');
        $errors = fopen('php://memory', 'w+');
        self::assertIsResource($output);
        self::assertIsResource($errors);
        $runner = new Runner('jib', new Project('/app'), static fn (): never => throw new LogicException(), self::COMMANDS, $output, $errors, $this->installed);

        self::assertTrue($runner->fatal(['type' => E_ERROR, 'message' => 'Too early to know about JSON']));
        self::assertSame('', stream_get_contents($output, offset: 0));

        $runner->run(['quiet', '--json']);
        self::assertTrue($runner->fatal(['type' => E_ERROR, 'message' => 'Too late']));
        self::assertFalse($runner->fatal(['type' => E_USER_WARNING, 'message' => 'Not fatal']));
        self::assertFalse($runner->fatal(null));
        self::assertSame('{"data":null}' . "\n", stream_get_contents($output, offset: 0));
        self::assertSame('', stream_get_contents($errors, offset: 0));
    }
}
