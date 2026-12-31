<?php

declare(strict_types=1);

namespace Sloop\Console\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Sloop\Console\CommandRegistry;
use Sloop\Console\DeclarationException;
use Sloop\Console\UsageException;

final class CommandRegistryTest extends TestCase
{
    private string $installed;

    protected function setUp(): void
    {
        $this->installed = tempnam(sys_get_temp_dir(), 'console-');
    }

    protected function tearDown(): void
    {
        unlink($this->installed);
    }

    /**
     * @param array<string, mixed>|string $extra
     * @param array<array-key, mixed>     $commands
     */
    private function registry(array|string $extra, array $commands = []): CommandRegistry
    {
        file_put_contents($this->installed, json_encode(['packages' => [
            ['name' => 'acme/none'],
            'not a package',
            ['name' => 'acme/tools', 'extra' => $extra],
        ]], \JSON_THROW_ON_ERROR));

        return new CommandRegistry('jib', $this->installed, $commands);
    }

    public function testCommandsOfPackagesAndOfTheApplicationAreSortedByName(): void
    {
        $registry = $this->registry(['sloop' => ['jib' => ['migrate:status' => 'Acme\Status', 'b' => 'Acme\B'], 'shipyard' => ['docker:init' => 'Acme\Init']]], ['make-it:a1' => 'App\Make', 'a' => 'App\A']);

        self::assertSame(['a', 'b', 'make-it:a1', 'migrate:status'], array_column($registry->commands(), 'name'));
        self::assertSame(['the jib file', 'acme/tools', 'the jib file', 'acme/tools'], array_column($registry->commands(), 'source'));
        self::assertSame('Acme\Status', $registry->find('migrate:status')->class);
        self::assertSame([], $registry->broken());
    }

    /**
     * @param array<string, mixed>|string $extra
     */
    #[DataProvider('extrasWithoutCommands')]
    public function testPackageWithoutCommandsIsSkipped(array|string $extra): void
    {
        self::assertSame([], $this->registry($extra)->commands());
        self::assertSame([], $this->registry($extra)->broken());
    }

    /**
     * @return iterable<string, array{array<string, mixed>|string}>
     */
    public static function extrasWithoutCommands(): iterable
    {
        yield 'another tool' => [['sloop' => ['shipyard' => ['docker:init' => 'Acme\Init']]]];
        yield 'another vendor' => [['laravel' => ['jib' => ['x' => 'Acme\X']]]];
        yield 'extra that is no table' => ['text'];
    }

    /**
     * @param array<string, mixed> $extra
     */
    #[DataProvider('brokenTables')]
    public function testBrokenTableIsReported(array $extra, string $reason): void
    {
        $registry = $this->registry($extra);

        self::assertSame([], $registry->commands());
        self::assertSame([$reason], array_column($registry->broken(), 'reason'));
        self::assertSame(['acme/tools'], array_column($registry->broken(), 'source'));
        self::assertNull($registry->broken()[0]->name);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function brokenTables(): iterable
    {
        yield 'sloop is null' => [['sloop' => null], 'Its extra.sloop must be a table, got null.'];
        yield 'jib is a string' => [['sloop' => ['jib' => 'Acme\X']], 'Its extra.sloop.jib must be a table of name => class, got string.'];
    }

    public function testOneBrokenEntryDoesNotTakeTheOthersAlong(): void
    {
        $registry = $this->registry(['sloop' => ['jib' => ['Bad' => 'Acme\Bad', 'n' => 5, 'good' => 'Acme\Good']]], ['App\List']);

        self::assertSame(['good'], array_column($registry->commands(), 'name'));
        self::assertSame(['Bad', 'n', '0'], array_column($registry->broken(), 'name'));
        self::assertSame('Its class must be a string, got int.', $registry->broken()[1]->reason);

        $this->expectException(DeclarationException::class);
        $this->expectExceptionMessageIsOrContains('The command "Bad" cannot run. A name is made of lower-case letters, digits, "-" and ":", and starts with a letter.');
        $registry->find('Bad');
    }

    #[DataProvider('brokenNames')]
    public function testNameOutsideTheFormIsRefused(string $name): void
    {
        self::assertSame([$name], array_column($this->registry([], [$name => 'App\X'])->broken(), 'name'));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function brokenNames(): iterable
    {
        yield 'empty' => [''];
        yield 'space' => ['a b'];
        yield 'starts with a digit' => ['1a'];
        yield 'starts with a hyphen' => ['-a'];
        yield 'ends with a colon' => ['a:'];
        yield 'two hyphens' => ['a--b'];
        yield 'line feed' => ["a\n"];
        yield 'letter outside ASCII' => ["\u{E9}"];
    }

    public function testNameThatIsRegisteredTwiceDoesNotRunEither(): void
    {
        $registry = $this->registry(['sloop' => ['jib' => ['migrate' => 'Acme\Migrate']]], ['migrate' => 'App\Migrate', 'acme:migrate' => 'Acme\Migrate']);

        self::assertSame(['acme:migrate'], array_column($registry->commands(), 'name'));

        $this->expectException(DeclarationException::class);
        $this->expectExceptionMessageIsOrContains('The command "migrate" cannot run. It is registered more than once: by acme/tools and by the jib file. Register one of the classes under another name in the jib file.');
        $registry->find('migrate');
    }

    public function testReasonThatTwoEntriesShareIsGivenOnce(): void
    {
        $registry = $this->registry(['sloop' => ['jib' => ['Migrate' => 'Acme\Migrate']]], ['Migrate' => 'App\Migrate']);
        self::assertCount(2, $registry->broken());

        $this->expectException(DeclarationException::class);
        $this->expectExceptionMessageMatches('/\AThe command "Migrate" cannot run\. A name is made of [^.]+\.\z/');
        $registry->find('Migrate');
    }

    public function testNamesThatAreRegisteredTwiceAreSorted(): void
    {
        $table    = ['seed' => 'Acme\Seed', 'migrate' => 'Acme\Migrate'];
        $registry = $this->registry(['sloop' => ['jib' => $table]], $table);

        self::assertSame(['migrate', 'seed'], array_column($registry->broken(), 'name'));
    }

    public function testNameWhoseOtherEntryIsBrokenDoesNotRunEither(): void
    {
        $registry = $this->registry(['sloop' => ['jib' => ['migrate' => 5]]], ['migrate' => 'App\Migrate']);

        self::assertSame([], $registry->commands());
        self::assertSame(['acme/tools', 'acme/tools and the jib file'], array_column($registry->broken(), 'source'));

        $this->expectException(DeclarationException::class);
        $this->expectExceptionMessageIsOrContains('The command "migrate" cannot run. Its class must be a string, got int. It is registered more than once: by acme/tools and by the jib file. Register one of the classes under another name in the jib file.');
        $registry->find('migrate');
    }

    public function testNameOfAConflictIsSuggested(): void
    {
        $registry = $this->registry(['sloop' => ['jib' => ['migrate' => 'Acme\Migrate']]], ['migrate' => 'App\Migrate']);

        $this->expectException(UsageException::class);
        $this->expectExceptionMessageIsOrContains('There is no command "migrat". Did you mean "migrate"?');
        $registry->find('migrat');
    }

    public function testPackageWithoutANameIsReportedAsSuch(): void
    {
        file_put_contents($this->installed, '{"packages":[{"extra":{"sloop":1}}]}');

        self::assertSame(['a package without a name'], array_column(new CommandRegistry('jib', $this->installed, [])->broken(), 'source'));
    }

    #[DataProvider('unreadableFiles')]
    public function testUnreadableFileIsAnError(string $content, string $message): void
    {
        file_put_contents($this->installed, $content);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIs(str_replace('{file}', $this->installed, $message));
        new CommandRegistry('jib', $this->installed, []);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function unreadableFiles(): iterable
    {
        // PHP 8.6 adds the place of the error.
        json_decode('{');
        yield 'broken JSON' => ['{', 'Cannot read {file} as JSON: ' . json_last_error_msg() . '. Run "composer install".'];
        yield 'text' => ['"x"', 'There is no list of packages in {file}. Composer 2 writes one.'];
        yield 'list of Composer 1' => ['[]', 'There is no list of packages in {file}. Composer 2 writes one.'];
        yield 'packages of another type' => ['{"packages":1}', 'There is no list of packages in {file}. Composer 2 writes one.'];
    }

    public function testMissingFileIsAnError(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIsOrContains('Cannot read ' . $this->installed . '.missing. Run "composer install".');

        new CommandRegistry('jib', $this->installed . '.missing', []);
    }
}
