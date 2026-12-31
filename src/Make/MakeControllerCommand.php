<?php

declare(strict_types=1);

namespace Sloop\Console\Make;

use RuntimeException;
use Sloop\Console\Argument;
use Sloop\Console\Command;
use Sloop\Console\CommandResult;
use Sloop\Console\Project;
use Sloop\Terminal\Output;
use Sloop\Terminal\WriteException;
use TypeError;

/**
 * Creates a controller to write in: `jib make:controller`.
 *
 * It has the methods that Router::resource() of sloopphp/framework registers.
 */
#[Command('Create a controller')]
final readonly class MakeControllerCommand
{
    /**
     * Methods, with their parameters.
     *
     * @var array<string, string>
     */
    private const array METHODS = [
        'index'  => '',
        'find'   => 'string $id',
        'create' => 'Request $request',
        'update' => 'Request $request, string $id',
        'delete' => 'string $id',
    ];

    /**
     * Create the file.
     *
     * @param  Output           $out     Output for the path of the file
     * @param  Project          $project Where the application is
     * @param  string           $name    Name of the controller, with or without "Controller" at the end
     * @return CommandResult    With the path of the file, from the root of the application, as "files", or an error if the controller cannot be created
     * @throws RuntimeException If the file cannot be written, or PHP cannot be started to check it
     * @throws TypeError        If the output has been closed. The file is there then
     * @throws WriteException   If the output does not take the path. The file is there then
     */
    public function run(
        Output $out,
        Project $project,
        #[Argument('Name of the controller, such as User or Admin/User')]
        string $name,
    ): CommandResult {
        return new ClassFile('Controllers', 'Controller')->create($out, $project, $name, self::source(...));
    }

    /**
     * Write the source of the class.
     *
     * Each method throws until it is written, so that a request to it is logged.
     *
     * @param  string $class Name of the class
     * @return string
     */
    private static function source(string $class): string
    {
        $methods = [];
        foreach (self::METHODS as $method => $parameters) {
            $methods[] = <<<PHP
                    public function {$method}({$parameters}): ResponseInterface
                    {
                        throw new LogicException('Write what {$method}() does.');
                    }

                PHP;
        }

        return <<<PHP
            use LogicException;
            use Psr\\Http\\Message\\ResponseInterface;
            use Sloop\\Http\\Controller\\Controller;
            use Sloop\\Http\\Request\\Request;

            final class {$class} extends Controller
            {

            PHP . implode("\n", $methods) . "}\n";
    }
}
