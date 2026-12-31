<?php

declare(strict_types=1);

namespace Sloop\Console\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/**
 * Runs the tool in a process of its own, with the commands of a package that is not this one.
 */
final class ConsoleTest extends TestCase
{
    /**
     * @param  list<string>               $words
     * @return array{int, string, string}
     */
    private function runTool(array $words, string $tool = 'jib'): array
    {
        $process = proc_open(
            [PHP_BINARY, '-d', 'log_errors=0', '-d', 'zend.exception_ignore_args=0', '-d', 'zend.exception_string_param_max_len=15', __DIR__ . '/Fixtures/project/' . $tool . '.php', ...$words],
            [1 => ['file', $output = tempnam(sys_get_temp_dir(), 'console-'), 'w'], 2 => ['file', $errors = tempnam(sys_get_temp_dir(), 'console-'), 'w']],
            $pipes,
        );
        self::assertIsResource($process);
        $code   = proc_close($process);
        $result = [$code, (string) file_get_contents($output), (string) file_get_contents($errors)];
        unlink($output);
        unlink($errors);

        return $result;
    }

    public function testCommandOfAnotherPackageRuns(): void
    {
        self::assertSame(
            [0, __DIR__ . \DIRECTORY_SEPARATOR . 'Fixtures' . \DIRECTORY_SEPARATOR . 'project' . "\n", "shutdown of the application\n"],
            $this->runTool(['acme:misbehave', 'nothing']),
        );
    }

    public function testWarningOfPhpDoesNotEndUpInTheJson(): void
    {
        [$code, $output, $errors] = $this->runTool(['acme:misbehave', 'warn', '--json']);

        self::assertSame([0, '{"data":{"how":"warn"}}' . "\n"], [$code, $output]);
        self::assertStringContainsString('Warning: A warning in ', $errors);
    }

    public function testWhatIsPrintedWhileTheCommandIsCreatedDoesNotEndUpInTheJson(): void
    {
        [$code, $output, $errors] = $this->runTool(['acme:chatter', 'quietly', '--json']);
        self::assertSame([0, '{"data":{"how":"quietly","volume":"low","to":""}}' . "\n"], [$code, $output]);
        self::assertStringStartsWith("Starting.\n\nWarning: A warning of the start in ", $errors);

        [$code, $output, $errors] = $this->runTool(['acme:chatter', 'fatal', '--json']);
        self::assertSame(1, $code);
        self::assertStringStartsWith('{"error":{"message":"Declaration of Acme\\\\Mismatch::take(): void must be compatible with', $output);
        self::assertSame(1, substr_count($output, "\n"));
        self::assertStringContainsString("\nFatal error: Declaration of ", $errors);

        self::assertStringStartsWith("Starting.\n\nWarning: A warning of the start in ", $this->runTool(['acme:chatter', 'quietly'])[1]);
    }

    /**
     * @param list<string> $words
     */
    #[DataProvider('linesThatLoadClasses')]
    public function testWhatIsPrintedWhileClassesAreLoadedDoesNotEndUpInTheJson(array $words, int $expected): void
    {
        [$code, $output, $errors] = $this->runTool([...$words, '--json'], 'workshop');

        self::assertSame($expected, $code);
        self::assertStringStartsWith('{"', $output);
        self::assertSame(1, substr_count($output, "\n"));
        self::assertStringContainsString("Loading Acme\\NoisyStart\nLoading Acme\\Volume\n", $errors);

        self::assertStringStartsWith("Loading Acme\\NoisyStart\nLoading Acme\\Volume\n", $this->runTool($words, 'workshop')[1]);
    }

    /**
     * @return iterable<string, array{list<string>, int}>
     */
    public static function linesThatLoadClasses(): iterable
    {
        yield 'list' => [[], 0];
        yield 'help' => [['acme:chatter', '--help'], 0];
        yield 'command' => [['acme:chatter', 'quietly'], 0];
        yield 'wrong line' => [['acme:chatter', '--nope'], 2];
    }

    public function testFlagForJsonAfterAValueThatLooksLikeTheEndOfTheOptionsMovesWhatIsPrinted(): void
    {
        [$code, $output, $errors] = $this->runTool(['acme:chatter', 'quietly', '--to', '--', '--json'], 'workshop');

        self::assertSame([0, '{"data":{"how":"quietly","volume":"low","to":"--"}}' . "\n"], [$code, $output]);
        self::assertStringStartsWith("Loading Acme\\NoisyStart\nLoading Acme\\Volume\nStarting.\n", $errors);
    }

    /**
     * @param list<string>     $end
     * @param non-empty-string $start
     */
    #[DataProvider('endsWithTheFlagForJson')]
    public function testLongTextThatIsPrintedBeforeTheLineIsReadGoesToTheErrorOutput(array $end, string $start): void
    {
        [$code, $output, $errors] = $this->runTool(['acme:chatter', 'quietly', ...$end], 'loudshop');

        self::assertSame(0, $code);
        self::assertStringStartsWith($start, $output);
        self::assertStringNotContainsString('xxx', $output);
        self::assertStringContainsString(str_repeat('x', 70_000), $errors);
    }

    /**
     * @return iterable<string, array{list<string>, non-empty-string}>
     */
    public static function endsWithTheFlagForJson(): iterable
    {
        yield 'flag' => [['--to', '--', '--json'], '{"data":{"how":"quietly","volume":"low","to":"--"}}' . "\n"];
        yield 'value' => [['--to', '--json'], "Loading Acme\\NoisyStart\nLoading Acme\\Volume\nStarting.\n"];
    }

    public function testCommandsOfTheToolFileRunUnlessAPackageHasTheirName(): void
    {
        self::assertSame(
            [0, '{"data":null}' . "\n"],
            \array_slice($this->runTool(['app:own', '--json']), 0, 2),
        );

        [$code, $output, $errors] = $this->runTool(['acme:twice']);
        self::assertSame([1, ''], [$code, $output]);
        self::assertStringStartsWith('The command "acme:twice" cannot run. It is registered more than once: by acme/tools and by the jib file.', $errors);
    }

    public function testValueThatLooksLikeTheFlagForJsonDoesNotMoveWhatIsPrinted(): void
    {
        [$code, $output, $errors] = $this->runTool(['acme:chatter', 'quietly', '--to', '--json'], 'workshop');

        self::assertSame([0, "shutdown of the application\n"], [$code, $errors]);
        self::assertStringStartsWith("Loading Acme\\NoisyStart\nLoading Acme\\Volume\nStarting.\n", $output);
    }

    public function testBrokenApplicationOnlyStopsACommandThatNeedsIt(): void
    {
        [$code, $output, $errors] = $this->runTool(['acme:needs', '--json']);

        self::assertSame(1, $code);
        self::assertStringStartsWith('{"error":{"message":"The application is broken.","errors":{"exception":[{"class":"RuntimeException",', $output);
        self::assertStringStartsWith("RuntimeException: The application is broken.\n", $errors);
        self::assertSame(0, $this->runTool(['acme:needs', '--help'])[0]);
    }

    public function testWrongLineHasItsOwnExitCode(): void
    {
        [$code, $output, $errors] = $this->runTool(['acme:nope']);

        self::assertSame([2, ''], [$code, $output]);
        self::assertStringStartsWith("There is no command \"acme:nope\".\nRun \"jib\" to list the commands", $errors);
    }

    public function testFailureKeepsTheLinesOfTheCommandApartFromTheReason(): void
    {
        $shutdown = "shutdown of the application\n";

        self::assertSame([1, "Trying.\n", "It did not work.\n" . $shutdown], $this->runTool(['acme:misbehave', 'fail']));
        self::assertSame(
            [1, '{"error":{"message":"It did not work.","errors":{"how":"fail"}}}' . "\n", "Trying.\nIt did not work.\n" . $shutdown],
            $this->runTool(['acme:misbehave', 'fail', '--json']),
        );
    }

    public function testToolListsTheCommandsThatPackagesGiveIt(): void
    {
        [$code, $output, $errors] = $this->runTool([], 'shipyard');

        self::assertSame([0, "shutdown of the application\n"], [$code, $errors]);
        self::assertStringStartsWith("Usage: shipyard <command> [arguments] [options]\n", $output);
        self::assertStringContainsString("\nacme:misbehave  Do what a command should not do\n", $output);
        self::assertSame(
            [0, '{"data":{"commands":[{"name":"acme:misbehave","description":"Do what a command should not do"}],"broken":[]}}' . "\n"],
            \array_slice($this->runTool(['--json'], 'shipyard'), 0, 2),
        );
    }

    /**
     * @param non-empty-string $message
     */
    #[DataProvider('fatalErrors')]
    public function testFatalErrorIsAFailureWithAnAnswer(string $words, string $message): void
    {
        [$code, $output, $errors] = $this->runTool([...explode(' ', $words), '--json']);

        self::assertSame(1, $code);
        $document = json_decode($output, true);
        self::assertIsArray($document);
        self::assertSame(['error'], array_keys($document));
        self::assertIsArray($document['error']);
        self::assertSame(['message'], array_keys($document['error']));
        $answer = $document['error']['message'];
        self::assertIsString($answer);
        self::assertStringStartsWith($message, $answer);
        self::assertStringContainsString($message, $errors);
        self::assertStringEndsWith("shutdown of the application\n", $errors);
        self::assertStringNotContainsString('hunter2', $errors);

        [$code, $output] = $this->runTool(explode(' ', $words));
        self::assertSame([1, ''], [$code, $output]);
    }

    /**
     * @return iterable<string, array{string, non-empty-string}>
     */
    public static function fatalErrors(): iterable
    {
        yield 'class that PHP refuses to load' => ['acme:mismatch', 'Declaration of Acme\Mismatch::take(): void must be compatible with'];
        yield 'time limit' => ['acme:misbehave time', 'Maximum execution time of 1 second exceeded'];
        yield 'memory limit' => ['acme:misbehave memory', 'Allowed memory size of 16777216 bytes exhausted'];
    }

    public function testJsonIsWrittenWithoutAnErrorOutput(): void
    {
        foreach ([['acme:nope', 2], ['acme:mismatch', 1], ['acme:misbehave nothing', 1]] as [$words, $expected]) {
            $process = proc_open(
                [PHP_BINARY, '-d', 'log_errors=0', __DIR__ . '/Fixtures/project/jib.php', ...explode(' ', $words), '--json'],
                [1 => ['file', $output = tempnam(sys_get_temp_dir(), 'console-'), 'w'], 2 => ['file', __FILE__, 'r']],
                $pipes,
            );
            self::assertIsResource($process);

            self::assertSame($expected, proc_close($process), $words);
            $document = json_decode((string) file_get_contents($output), true);
            unlink($output);
            self::assertIsArray($document, $words);
            self::assertSame(['error'], array_keys($document));
        }
    }

    public function testMemoryThatRunsOutWhileTheJsonIsWrittenIsAFailureWithAnAnswer(): void
    {
        [$code, $output] = $this->runTool(['acme:misbehave', 'large', '--json']);

        self::assertSame(1, $code);
        self::assertStringStartsWith('{"error":{"message":"Allowed memory size of ', $output);
    }

    public function testBufferThatPhpKeepsOpenDoesNotChangeTheReport(): void
    {
        [$code, $output, $errors] = $this->runTool(['acme:misbehave', 'stuck', '--json']);

        self::assertSame([0, "shutdown of the application\n"], [$code, $errors]);
        self::assertStringStartsWith('{"data":{"how":"stuck"}}' . "\nline 0\n", $output);
    }

    public function testCommandThatExitsKeepsItsExitCode(): void
    {
        self::assertSame([7, ''], \array_slice($this->runTool(['acme:misbehave', 'exit', '--json']), 0, 2));
    }

    #[TestWith(['echo'])]
    #[TestWith(['open'])]
    public function testOutputThatDoesNotTakeWhatIsPrintedIsAFailureWithAReason(string $how): void
    {
        if (PHP_OS_FAMILY === 'Windows' && $how === 'echo') {
            self::markTestSkipped('PHP on Windows does not tell when an output that is only open for reading refuses a short text.');
        }
        $process = proc_open(
            [PHP_BINARY, __DIR__ . '/Fixtures/project/jib.php', 'acme:misbehave', $how],
            [1 => ['file', __FILE__, 'r'], 2 => ['file', $errors = tempnam(sys_get_temp_dir(), 'console-'), 'w']],
            $pipes,
        );
        self::assertIsResource($process);
        $code = proc_close($process);

        self::assertSame([1, "shutdown of the application\nCould not write to the output.\n"], [$code, file_get_contents($errors)]);
        unlink($errors);
    }

    #[TestWith(['lines'])]
    #[TestWith(['echo'])]
    #[TestWith(['open'])]
    public function testReaderThatIsGoneEndsTheRunQuietly(string $how): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            self::markTestSkipped('Windows has no SIGPIPE, whose exit code this is.');
        }
        $process = proc_open(
            [PHP_BINARY, __DIR__ . '/Fixtures/project/jib.php', 'acme:misbehave', $how],
            [1 => ['pipe', 'w'], 2 => ['file', $errors = tempnam(sys_get_temp_dir(), 'console-'), 'w']],
            $pipes,
        );
        self::assertIsResource($process);
        self::assertSame("line 0\n", fgets($pipes[1]));
        fclose($pipes[1]);
        $code = proc_close($process);

        self::assertSame([141, "shutdown of the application\n"], [$code, file_get_contents($errors)]);
        unlink($errors);
    }
}
