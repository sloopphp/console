<?php

declare(strict_types=1);

namespace Sloop\Console\Tests;

use App\Controllers\Admin\UserController;
use App\Models\Item;
use App\Models\User;
use BcMath\Number;
use FilesystemIterator;
use LogicException;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresOperatingSystemFamily;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use Sloop\Console\Make\PhpSyntax;
use Sloop\Console\Project;
use Sloop\Console\Runner;
use Sloop\Console\Tests\Fixtures\FullDisk;
use Sloop\Container\Container;
use Sloop\Database\Result;
use Sloop\Http\Response\ApiResponseFormatter;
use Sloop\Http\Response\ResponseFormatterInterface;
use Sloop\Http\RouteRequestHandler;
use Sloop\Routing\Router;
use SplFileInfo;

/**
 * The files that the commands should create are in Fixtures/app, where PHPStan
 * and the other gates check them as they check this package.
 */
final class MakeCommandsTest extends TestCase
{
    private const string MANIFEST = '{"autoload":{"psr-4":{"App\\\\":"src/"}}}';

    private const string NO_NAMESPACE = 'No namespace is loaded from src/. Add one to autoload.psr-4 in composer.json, such as "App\\\\": "src/".';

    private string $directory;

    private string $installed;

    public static function setUpBeforeClass(): void
    {
        // PHP keeps the function that a line of Runner called first, so RunnerTest needs these to be there from the start.
        require_once __DIR__ . '/Fixtures/shutdown_functions.php';
    }

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . \DIRECTORY_SEPARATOR . 'console-make-' . bin2hex(random_bytes(8));
        mkdir($this->directory);
        file_put_contents($this->directory . '/composer.json', self::MANIFEST);

        // Composer copies the composer.json of each package into installed.json.
        $this->installed = tempnam(sys_get_temp_dir(), 'console-');
        file_put_contents($this->installed, '{"packages":[' . file_get_contents(__DIR__ . '/../composer.json') . ']}');
    }

    protected function tearDown(): void
    {
        unlink($this->installed);
        $files = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->directory, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($files as $file) {
            if ($file instanceof SplFileInfo) {
                $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
            }
        }
        rmdir($this->directory);
    }

    /**
     * @return array{int, string, string}
     */
    private function jib(string ...$words): array
    {
        return $this->runIn($this->directory, ...$words);
    }

    /**
     * @return array{int, string, string}
     */
    private function runIn(string $basePath, string ...$words): array
    {
        $output = fopen('php://memory', 'w+');
        $errors = fopen('php://memory', 'w+');
        self::assertIsResource($output);
        self::assertIsResource($errors);
        $code = new Runner(
            'jib',
            new Project($basePath),
            static fn (): ContainerInterface => throw new RuntimeException('The application is broken.'),
            [],
            $output,
            $errors,
            $this->installed,
        )->run(array_values($words));

        return [$code, (string) stream_get_contents($output, offset: 0), (string) stream_get_contents($errors, offset: 0)];
    }

    private function assertRefused(string $message, string ...$words): void
    {
        [$code, , $errors] = $this->jib(...$words);

        self::assertSame(1, $code);
        self::assertStringContainsString($message, $errors);
        self::assertDirectoryDoesNotExist($this->directory . '/src');
    }

    /**
     * @param list<string> $words
     */
    #[DataProvider('classes')]
    public function testCreatesTheClass(array $words, string $path): void
    {
        $path = str_replace('/', \DIRECTORY_SEPARATOR, $path);

        self::assertSame([0, 'Created: ' . $path . "\n", ''], $this->jib(...$words));
        self::assertFileEquals(__DIR__ . '/Fixtures/app/' . $path, $this->directory . '/' . $path);
    }

    /**
     * @return iterable<string, array{list<string>, string}>
     */
    public static function classes(): iterable
    {
        yield 'controller' => [['make:controller', 'Admin/User'], 'src/Controllers/Admin/UserController.php'];
        yield 'controller with its suffix' => [['make:controller', 'Admin/UserController'], 'src/Controllers/Admin/UserController.php'];
        yield 'service' => [['make:service', 'User'], 'src/Services/UserService.php'];
        yield 'service with its suffix' => [['make:service', 'UserService'], 'src/Services/UserService.php'];
        yield 'model with names in camelCase' => [['make:model', 'User', 'id:int', 'createdTime:string'], 'src/Models/User.php'];
        yield 'model with names in snake_case and every type' => [
            ['make:model', 'Item', 'id:int', 'order_id:int', 'weight:float', 'sold:bool', 'address_1:string:null', 'shipped:DateTimeImmutable:null', 'price:Number'],
            'src/Models/Item.php',
        ];
    }

    public function testListsTheFileInTheJson(): void
    {
        [$code, $output] = $this->jib('make:service', 'User', '--json');

        self::assertSame(0, $code);
        self::assertSame(
            ['data' => ['files' => [implode(\DIRECTORY_SEPARATOR, ['src', 'Services', 'UserService.php'])]]],
            json_decode($output, true),
        );
    }

    #[DataProvider('routesOfAResource')]
    public function testAControllerTakesTheRequestsOfAResource(string $method, string $path, string $action): void
    {
        $router = new Router();
        $router->resource('/users', UserController::class);
        $match = $router->resolve($method, $path);
        self::assertNotNull($match);
        $formatter = new ApiResponseFormatter();
        $container = new Container();
        $container->instance(ResponseFormatterInterface::class, $formatter);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessageIs('Write what ' . $action . '() does.');

        new RouteRequestHandler($container, $match[0], $match[1], $formatter)->handle(new ServerRequest($method, $path));
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function routesOfAResource(): iterable
    {
        yield 'index' => ['GET', '/users', 'index'];
        yield 'find' => ['GET', '/users/5', 'find'];
        yield 'create' => ['POST', '/users', 'create'];
        yield 'update' => ['PUT', '/users/5', 'update'];
        yield 'delete' => ['DELETE', '/users/5', 'delete'];
    }

    public function testAModelTakesTheRowsOfAQuery(): void
    {
        $row = ['order_id' => 7, 'id' => 1, 'weight' => 1.5, 'sold' => true, 'address_1' => null, 'shipped' => null, 'price' => new Number('9.90')];

        $item = new Result([$row])->toObjects(Item::class)[0];
        $user = new Result([['id' => 1, 'createdTime' => 'now']])->toObjects(User::class)[0];

        self::assertSame([1, 7, null], [$item->id, $item->orderId, $item->address1]);
        self::assertSame('now', $user->createdTime);
    }

    #[DataProvider('namesAgainstTheForm')]
    public function testRefusesANameAgainstTheForm(string $name): void
    {
        [$code, $output] = $this->jib('make:service', '--json', '--', $name);

        self::assertSame(1, $code);
        self::assertSame(
            ['error' => ['message' => 'A name is made of letters and digits, and starts with an upper-case letter, such as User or Admin/User, got "' . $name . '".']],
            json_decode($output, true),
        );
        self::assertDirectoryDoesNotExist($this->directory . '/src');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function namesAgainstTheForm(): iterable
    {
        yield 'empty' => [''];
        yield 'lower case' => ['user'];
        yield 'lower case below' => ['Admin/user'];
        yield 'parent directory' => ['../User'];
        yield 'parent directory below' => ['Admin/../User'];
        yield 'root' => ['/User'];
        yield 'slash at the end' => ['Admin/'];
        yield 'backslash' => ['Admin\\User'];
        yield 'extension' => ['User.php'];
        yield 'digit first' => ['1User'];
        yield 'code' => ['User{}class Other'];
        yield 'line feed at the end' => ["User\n"];
        yield 'letter that is not of ASCII' => ['Üser'];
    }

    #[DataProvider('columnsAgainstTheForm')]
    public function testRefusesAColumnAgainstTheForm(string $column): void
    {
        [$code, $output] = $this->jib('make:model', 'Item', '--json', '--', 'id:int', $column);

        self::assertSame(1, $code);
        self::assertSame(
            ['error' => ['message' => 'A column is written as name:type, or name:type:null if it can be null, with a name in snake_case or camelCase, such as order_id:int, got "' . $column . '".']],
            json_decode($output, true),
        );
        self::assertDirectoryDoesNotExist($this->directory . '/src');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function columnsAgainstTheForm(): iterable
    {
        yield 'without a type' => ['name'];
        yield 'without a name' => [':int'];
        yield 'something else than null' => ['name:string:nullable'];
        yield 'null twice' => ['name:string:null:null'];
        yield 'null of PHP' => ['name:?string'];
        yield 'variable' => ['$name:string'];
        yield 'hyphen' => ['user-name:string'];
        yield 'upper case' => ['ORDER_ID:int'];
        yield 'both cases' => ['order_Id:int'];
        yield 'two underscores' => ['order__id:int'];
        yield 'underscore first' => ['_id:int'];
        yield 'underscore at the end' => ['id_:int'];
        yield 'code' => ['x, public string $y:int'];
        yield 'line feed at the end' => ["name:string\n"];
    }

    #[DataProvider('typesThatNoColumnHas')]
    public function testRefusesATypeThatNoColumnHas(string $type): void
    {
        $this->assertRefused(
            'The type of the column "note" must be one of int, float, string, bool, DateTimeImmutable, Number, got "' . $type . '".',
            'make:model',
            'Item',
            'note:' . $type,
        );
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function typesThatNoColumnHas(): iterable
    {
        yield 'of a database' => ['varchar'];
        yield 'of PHP' => ['self'];
        yield 'in another case' => ['String'];
    }

    public function testAModelNeedsAColumn(): void
    {
        [$code] = $this->jib('make:model', 'Item');

        self::assertSame(2, $code);
        self::assertDirectoryDoesNotExist($this->directory . '/src');
    }

    /**
     * @param list<string> $words
     */
    #[DataProvider('classesPhpDoesNotAccept')]
    public function testRefusesAClassThatPhpDoesNotAccept(array $words): void
    {
        [$code, , $errors] = $this->jib(...$words);

        self::assertSame(1, $code);
        self::assertMatchesRegularExpression('/PHP does not accept the class: [A-Z][A-Za-z ]+ error: .+ on line \d+\n/', $errors);
        self::assertDirectoryDoesNotExist($this->directory . '/src');
    }

    /**
     * @return iterable<string, array{list<string>}>
     */
    public static function classesPhpDoesNotAccept(): iterable
    {
        yield 'keyword' => [['make:model', 'List', 'id:int']];
        yield 'name that the file imports' => [['make:controller', 'Controller']];
        yield 'column twice' => [['make:model', 'Item', 'id:int', 'id:string']];
        yield 'property twice' => [['make:model', 'Item', 'order_id:int', 'orderId:int']];
        yield 'this' => [['make:model', 'Item', 'this:int']];
    }

    public function testKeepsAFileThatIsAlreadyThere(): void
    {
        mkdir($this->directory . '/src/Services', recursive: true);
        file_put_contents($this->directory . '/src/Services/UserService.php', 'Mine.');

        [$code, , $errors] = $this->jib('make:service', 'User');

        self::assertSame(1, $code);
        self::assertStringContainsString('The file ' . implode(\DIRECTORY_SEPARATOR, ['src', 'Services', 'UserService.php']) . ' already exists.', $errors);
        self::assertStringEqualsFile($this->directory . '/src/Services/UserService.php', 'Mine.');
    }

    #[DataProvider('manifestsWithANamespace')]
    public function testTakesTheNamespaceThatComposerLoadsFromSrc(string $prefixes, string $expected): void
    {
        file_put_contents($this->directory . '/composer.json', '{"autoload":{"psr-4":' . $prefixes . '}}');

        self::assertSame(0, $this->jib('make:service', 'User')[0]);
        self::assertStringContainsString("\nnamespace " . $expected . ";\n", (string) file_get_contents($this->directory . '/src/Services/UserService.php'));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function manifestsWithANamespace(): iterable
    {
        yield 'without a slash' => ['{"Shop\\\\":"src"}', 'Shop\\Services'];
        yield 'from the current directory' => ['{"Shop\\\\":"./src/"}', 'Shop\\Services'];
        yield 'one of several directories' => ['{"Shop\\\\":["generated/","src/"]}', 'Shop\\Services'];
        yield 'next to others' => ['{"Lib\\\\":"lib/src/","Shop\\\\":"src/","Old\\\\":"src/Old/"}', 'Shop\\Services'];
        yield 'of two words' => ['{"Acme\\\\Shop\\\\":"src/"}', 'Acme\\Shop\\Services'];
        yield 'of other letters' => ['{"_Müller2\\\\":"src/"}', '_Müller2\\Services'];
        yield 'none' => ['{"":"src/"}', 'Services'];
    }

    #[DataProvider('manifestsWithoutANamespace')]
    public function testRefusesAManifestThatDoesNotNameOneNamespace(string $manifest, string $message): void
    {
        file_put_contents($this->directory . '/composer.json', $manifest);

        $this->assertRefused($message, 'make:service', 'User');
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function manifestsWithoutANamespace(): iterable
    {
        yield 'no autoload' => ['{}', self::NO_NAMESPACE];
        yield 'code' => ['{"autoload":{"psr-4":{"App; exit; //\\\\":"src/"}}}', '"App; exit; //" in autoload.psr-4 of composer.json is not the name of a namespace.'];
        yield 'empty word' => ['{"autoload":{"psr-4":{"App\\\\\\\\Shop\\\\":"src/"}}}', 'is not the name of a namespace.'];
        yield 'empty word at the end' => ['{"autoload":{"psr-4":{"App\\\\\\\\":"src/"}}}', '"App\\" in autoload.psr-4 of composer.json is not the name of a namespace.'];
        yield 'digit first' => ['{"autoload":{"psr-4":{"App\\\\1Shop\\\\":"src/"}}}', 'is not the name of a namespace.'];
        yield 'line feed at the end' => ['{"autoload":{"psr-4":{"App\\n":"src/"}}}', 'is not the name of a namespace.'];
        yield 'not an object' => ['1', self::NO_NAMESPACE];
        yield 'autoload is not an object' => ['{"autoload":1}', self::NO_NAMESPACE];
        yield 'no psr-4' => ['{"autoload":{"classmap":["src/"]}}', self::NO_NAMESPACE];
        yield 'psr-4 is not an object' => ['{"autoload":{"psr-4":"src/"}}', self::NO_NAMESPACE];
        yield 'another directory' => ['{"autoload":{"psr-4":{"App\\\\":"app/"}}}', self::NO_NAMESPACE];
        yield 'below src' => ['{"autoload":{"psr-4":{"App\\\\Services\\\\":"src/Services/"}}}', self::NO_NAMESPACE];
        yield 'above src' => ['{"autoload":{"psr-4":{"App\\\\":"../src/"}}}', self::NO_NAMESPACE];
        yield 'directory is not a text' => ['{"autoload":{"psr-4":{"App\\\\":1}}}', self::NO_NAMESPACE];
        yield 'two' => [
            '{"autoload":{"psr-4":{"App\\\\":"src/","Shop\\\\":"src"}}}',
            'More than one namespace is loaded from src/ in composer.json: "App" and "Shop". Leave one of them.',
        ];
    }

    public function testSaysWhyTheManifestCannotBeRead(): void
    {
        file_put_contents($this->directory . '/composer.json', '{');
        json_decode('{');
        $reason = json_last_error_msg();

        [$code, $output] = $this->jib('make:service', 'User', '--json');

        self::assertSame(1, $code);
        self::assertSame(
            ['error' => ['message' => 'Cannot read ' . $this->directory . \DIRECTORY_SEPARATOR . 'composer.json as JSON: ' . $reason . '.']],
            json_decode($output, true),
        );
    }

    public function testSaysThatThereIsNoManifest(): void
    {
        unlink($this->directory . '/composer.json');

        $this->assertRefused(
            'Cannot read ' . $this->directory . \DIRECTORY_SEPARATOR . 'composer.json, which names the namespace of the application.',
            'make:service',
            'User',
        );
    }

    public function testSaysWhichFileCouldNotBeCreated(): void
    {
        file_put_contents($this->directory . '/src', 'A file in the place of the directory.');
        set_error_handler(static fn (): bool => true);

        try {
            [$code, , $errors] = $this->jib('make:service', 'User');
        } finally {
            restore_error_handler();
        }

        self::assertSame(1, $code);
        self::assertStringContainsString(
            'The file ' . implode(\DIRECTORY_SEPARATOR, [$this->directory, 'src', 'Services', 'UserService.php']) . ' could not be created.',
            $errors,
        );
    }

    public function testDeletesAFileThatCouldNotBeWritten(): void
    {
        FullDisk::mount();
        try {
            [$code, , $errors] = $this->runIn(FullDisk::ROOT, 'make:service', 'User');
        } finally {
            FullDisk::unmount();
        }

        $file = implode(\DIRECTORY_SEPARATOR, [FullDisk::ROOT, 'src', 'Services', 'UserService.php']);
        self::assertSame(1, $code);
        self::assertStringContainsString('The file ' . $file . ' could not be written.', $errors);
        self::assertSame([$file], FullDisk::$opened);
        self::assertSame([$file], FullDisk::$deleted);
    }

    #[RequiresOperatingSystemFamily('Linux')]
    public function testCreatesDirectoriesWithThePermissionsThatTheUmaskLeaves(): void
    {
        $before = umask(0);
        try {
            $this->jib('make:service', 'User');
        } finally {
            umask($before);
        }

        self::assertSame(0o777, fileperms($this->directory . '/src/Services') & 0o777);
    }

    public function testSaysThatPhpCannotBeStarted(): void
    {
        $binary = $this->directory . \DIRECTORY_SEPARATOR . 'no-php';
        set_error_handler(static fn (): bool => true);

        try {
            $message = new PhpSyntax($binary)->error('<?php');
        } catch (RuntimeException $exception) {
            $message = $exception->getMessage();
        } finally {
            restore_error_handler();
        }

        self::assertSame('PHP could not be started to check the source: ' . $binary, $message);
    }
}
