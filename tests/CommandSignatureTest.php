<?php

declare(strict_types=1);

namespace Sloop\Console\Tests;

use Closure;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Sloop\Console\Argument;
use Sloop\Console\Command;
use Sloop\Console\CommandResult;
use Sloop\Console\CommandSignature;
use Sloop\Console\DeclarationException;
use Sloop\Console\Option;
use Sloop\Console\Project;
use Sloop\Console\Tests\Fixtures\Answer;
use Sloop\Console\Tests\Fixtures\NoCases;
use Sloop\Console\Tests\Fixtures\Quiet;
use Sloop\Terminal\Output;

final class CommandSignatureTest extends TestCase
{
    public function testOnlyAConstructorWithParametersNeedsTheApplication(): void
    {
        self::assertTrue(CommandSignature::of(Answer::class)->needsApplication);
        self::assertFalse(CommandSignature::of(Quiet::class)->needsApplication);
        self::assertFalse(CommandSignature::of(new #[Command('')] class () {
            public function __construct()
            {
            }

            public function run(): CommandResult
            {
                return CommandResult::success();
            }
        }::class)->needsApplication);
    }

    public function testClassKeepsTheNameItIsDeclaredWith(): void
    {
        self::assertSame(Quiet::class, CommandSignature::of('\\' . Quiet::class)->class);
    }

    #[DataProvider('brokenCommands')]
    public function testBrokenCommandIsRefused(object $command, string $reason): void
    {
        try {
            CommandSignature::of($command::class);
        } catch (DeclarationException $exception) {
            self::assertSame(str_replace('{class}', $command::class, $reason), $exception->getMessage());

            return;
        }
        self::fail('The command was accepted.');
    }

    /**
     * @return iterable<string, array{object, string}>
     */
    public static function brokenCommands(): iterable
    {
        yield 'no attribute' => [new class () {
        }, 'The class {class} has no #[Command] with a description.'];
        yield 'no run()' => [new #[Command('')] class () {
        }, 'The class {class} has no public method run().'];
        yield 'run() that is not public' => [new #[Command('')] class () {
            protected function run(): CommandResult
            {
                return CommandResult::success();
            }
        }, 'The class {class} has no public method run().'];
        yield 'run() without a return type' => [new #[Command('')] class () {
            /**
             * @return CommandResult
             */
            public function run()
            {
                return CommandResult::success();
            }
        }, 'The method run() of {class} must have the return type ' . CommandResult::class . '.'];
        yield 'run() with another return type' => [new #[Command('')] class () {
            public function run(): int
            {
                return 0;
            }
        }, 'The method run() of {class} must have the return type ' . CommandResult::class . '.'];
        yield 'run() that can return null' => [new #[Command('')] class () {
            public function run(): ?CommandResult
            {
                return random_int(0, 1) === 0 ? null : CommandResult::success();
            }
        }, 'The method run() of {class} must have the return type ' . CommandResult::class . '.'];

        foreach (self::brokenParameters() as $name => [$run, $reason]) {
            yield $name => [$run, $reason];
        }
    }

    /**
     * @return iterable<string, array{object, string}>
     */
    private static function brokenParameters(): iterable
    {
        yield 'service in run()' => [new #[Command('')] class () {
            public function run(Closure $service): CommandResult
            {
                return CommandResult::success([$service]);
            }
        }, 'The parameter $service of run() needs #[Argument] or #[Option], or the type ' . Output::class . ' or ' . Project::class . '. A command receives other objects in its constructor.'];
        yield 'variadic output' => [new #[Command('')] class () {
            public function run(Output ...$out): CommandResult
            {
                return CommandResult::success([$out]);
            }
        }, 'The parameter $out of run() needs #[Argument] or #[Option], or the type ' . Output::class . ' or ' . Project::class . '. A command receives other objects in its constructor.'];
        yield 'parameter without a type' => [new #[Command('')] class () {
            /**
             * @param string $name
             */
            public function run($name): CommandResult
            {
                return CommandResult::success([$name]);
            }
        }, 'The parameter $name of run() needs #[Argument] or #[Option], or the type ' . Output::class . ' or ' . Project::class . '. A command receives other objects in its constructor.'];
        yield 'argument and option' => [new #[Command('')] class () {
            public function run(#[Argument('')] #[Option('name', '')] string $name): CommandResult
            {
                return CommandResult::success([$name]);
            }
        }, 'The parameter $name of run() cannot be both an argument and an option.'];
        yield 'float' => [new #[Command('')] class () {
            public function run(#[Argument('')] float $rate): CommandResult
            {
                return CommandResult::success([$rate]);
            }
        }, 'The parameter $rate of run() must be a string, an int, a bool, an array or an enum with values.'];
        yield 'union' => [new #[Command('')] class () {
            public function run(#[Argument('')] string|int $id): CommandResult
            {
                return CommandResult::success([$id]);
            }
        }, 'The parameter $id of run() must be a string, an int, a bool, an array or an enum with values.'];
        yield 'variadic argument' => [new #[Command('')] class () {
            public function run(#[Argument('')] string ...$names): CommandResult
            {
                return CommandResult::success([$names]);
            }
        }, 'The parameter $names of run() must be a string, an int, a bool, an array or an enum with values.'];
        yield 'enum without cases' => [new #[Command('')] class () {
            public function run(#[Argument('')] NoCases $kind): CommandResult
            {
                return CommandResult::success([$kind]);
            }
        }, 'The parameter $kind of run() is of the enum ' . NoCases::class . ', which has no cases.'];
        yield 'bool argument' => [new #[Command('')] class () {
            public function run(#[Argument('')] bool $force = false): CommandResult
            {
                return CommandResult::success([$force]);
            }
        }, 'The parameter $force of run() is a bool, which only an option can be.'];
        yield 'flag that is on by default' => [new #[Command('')] class () {
            public function run(#[Option('force', '')] bool $force = true): CommandResult
            {
                return CommandResult::success([$force]);
            }
        }, 'The parameter $force of run() is a bool that is not false by default, so the command line could not change it.'];
        yield 'name of an option' => [new #[Command('')] class () {
            public function run(#[Option('--force', '')] bool $force = false): CommandResult
            {
                return CommandResult::success([$force]);
            }
        }, 'The parameter $force of run() has the option name "--force". A name is made of lower-case letters, digits and single hyphens, and starts with a letter.'];
        yield 'name of an option with a line feed' => [new #[Command('')] class () {
            public function run(#[Option("force\n", '')] bool $force = false): CommandResult
            {
                return CommandResult::success([$force]);
            }
        }, 'The parameter $force of run() has the option name "' . "force\n" . '". A name is made of lower-case letters, digits and single hyphens, and starts with a letter.'];
        yield 'global option' => [new #[Command('')] class () {
            public function run(#[Option('json', '')] bool $json = false): CommandResult
            {
                return CommandResult::success([$json]);
            }
        }, 'The parameter $json of run() has the option name "json", which every command already has.'];
        yield 'two options of one name' => [new #[Command('')] class () {
            public function run(#[Option('a', '')] int $a = 0, #[Option('b', '')] int $b = 0, #[Option('a', '')] int $c = 0): CommandResult
            {
                return CommandResult::success([$a, $b, $c]);
            }
        }, 'Two parameters of run() have the option name "a".'];
        yield 'argument after a list' => [new #[Command('')] class () {
            /**
             * @param list<string> $files
             */
            public function run(#[Argument('')] array $files, #[Option('x', '')] ?int $x, #[Argument('')] string $to): CommandResult
            {
                return CommandResult::success([$files, $x, $to]);
            }
        }, 'The parameter $files of run() takes the rest of the arguments, so $to cannot follow it.'];
        yield 'required argument after an optional one' => [new #[Command('')] class () {
            public function run(#[Argument('')] ?string $from, #[Argument('')] string $to): CommandResult
            {
                return CommandResult::success([$from, $to]);
            }
        }, 'The parameter $to of run() is required, so it cannot follow $from, which is not.'];
    }

    public function testClassThatCannotBeCreatedIsRefused(): void
    {
        $this->expectException(DeclarationException::class);
        $this->expectExceptionMessageIs('The class ' . Fixtures\NotCreatable::class . ' cannot be created.');

        CommandSignature::of(Fixtures\NotCreatable::class);
    }

    public function testRequiredArgumentsAndOptionsCanBeMixed(): void
    {
        $command = CommandSignature::of(new #[Command('')] class () {
            public function run(#[Option('a', '')] int $a, #[Argument('')] string $b, Output $out, #[Argument('')] string $c, #[Argument('')] ?string $d): CommandResult
            {
                return CommandResult::success([$a, $b, $c, $d, $out]);
            }
        }::class);

        self::assertSame(['b', 'c', 'd'], array_column($command->arguments(), 'name'));
        self::assertSame([true, true, false], array_column($command->arguments(), 'required'));
        self::assertSame([true], array_column($command->options(), 'required'));
        self::assertFalse($command->parameters[2]->required);
    }

    public function testFlagNeedsNoDefault(): void
    {
        $command = CommandSignature::of(new #[Command('')] class () {
            public function run(#[Option('force', '')] bool $force): CommandResult
            {
                return CommandResult::success([$force]);
            }
        }::class);

        self::assertFalse($command->options()[0]->required);
        self::assertFalse($command->options()[0]->default);
    }

    public function testFileWithASyntaxErrorIsRefusedWithItsPlace(): void
    {
        $file   = __DIR__ . \DIRECTORY_SEPARATOR . 'Fixtures' . \DIRECTORY_SEPARATOR . 'syntax_error.txt';
        $loader = static function (string $class) use ($file): void {
            if ($class === 'App\SyntaxError') {
                require $file;
            }
        };
        spl_autoload_register($loader);
        try {
            CommandSignature::of('App\SyntaxError');
            self::fail('The class was accepted.');
        } catch (DeclarationException $exception) {
            self::assertStringStartsWith('The class App\SyntaxError cannot be read: syntax error', $exception->getMessage());
            self::assertStringEndsWith(' (' . $file . ':3)', $exception->getMessage());
        } finally {
            spl_autoload_unregister($loader);
        }
    }
}
