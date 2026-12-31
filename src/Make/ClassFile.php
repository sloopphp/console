<?php

declare(strict_types=1);

namespace Sloop\Console\Make;

use Closure;
use RuntimeException;
use Sloop\Console\CommandResult;
use Sloop\Console\Project;
use Sloop\Terminal\Output;
use Sloop\Terminal\WriteException;
use TypeError;

/**
 * Creates the file of a class in the application.
 *
 * @internal Not part of the public API. It may change without notice.
 */
final readonly class ClassFile
{
    /**
     * Form of a name: words that start with an upper-case letter, with slashes between them.
     *
     * @var string
     */
    private const string NAME = '~\A[A-Z][A-Za-z0-9]*(?:/[A-Z][A-Za-z0-9]*)*\z~';

    /**
     * Choose where the classes go.
     *
     * @param string $directory Directory under src/, which is also the end of the namespace
     * @param string $suffix    What the name of each class ends with
     */
    public function __construct(private string $directory, private string $suffix = '')
    {
    }

    /**
     * Create the file, unless it is already there.
     *
     * @param  Output                  $out     Output for the path of the file
     * @param  Project                 $project Where the application is
     * @param  string                  $name    Name from the command line, such as User or Admin/User
     * @param  Closure(string): string $body    Gives what follows the namespace, for the name of the class
     * @return CommandResult           With the path of the file, from the root of the application, as "files", or an error if the class cannot be created
     * @throws RuntimeException        If the file cannot be written, or PHP cannot be started to check it
     * @throws TypeError               If the output has been closed. The file is there then
     * @throws WriteException          If the output does not take the path. The file is there then
     */
    public function create(Output $out, Project $project, string $name, Closure $body): CommandResult
    {
        try {
            $path = $this->write($project->basePath, $name, $body);
        } catch (RefusedException $exception) {
            return CommandResult::error($exception->getMessage());
        }
        $out->line('Created: ', $path);

        return CommandResult::success(['files' => [$path]]);
    }

    /**
     * Check the class and write it.
     *
     * @param  string                  $basePath Root of the application
     * @param  string                  $name     Name from the command line
     * @param  Closure(string): string $body     Gives what follows the namespace
     * @return string                  Path from the root of the application
     * @throws RefusedException        If the class cannot be created
     * @throws RuntimeException        If the file cannot be written, or PHP cannot be started to check it
     */
    private function write(string $basePath, string $name, Closure $body): string
    {
        if (preg_match(self::NAME, $name) !== 1) {
            throw new RefusedException('A name is made of letters and digits, and starts with an upper-case letter, such as User or Admin/User, got "' . $name . '".');
        }
        $words     = explode('/', str_ends_with($name, $this->suffix) ? $name : $name . $this->suffix);
        $path      = implode(\DIRECTORY_SEPARATOR, [SourceNamespace::DIRECTORY, $this->directory, ...$words]) . '.php';
        $class     = array_pop($words);
        $namespace = ltrim(implode('\\', [SourceNamespace::find($basePath), $this->directory, ...$words]), '\\');
        $source    = "<?php\n\ndeclare(strict_types=1);\n\nnamespace " . $namespace . ";\n\n" . $body($class);
        $file      = $basePath . \DIRECTORY_SEPARATOR . $path;
        if (file_exists($file)) {
            throw new RefusedException('The file ' . $path . ' already exists.');
        }

        $problem = new PhpSyntax(\PHP_BINARY)->error($source);
        if ($problem !== null) {
            throw new RefusedException('PHP does not accept the class: ' . $problem);
        }
        self::save($file, $source);

        return $path;
    }

    /**
     * Write a new file, and create its directory.
     *
     * A file that is written only in part is deleted.
     *
     * @param  string           $file   Path of the file
     * @param  string           $source Source of the class
     * @return void
     * @throws RuntimeException If the file cannot be written
     */
    private static function save(string $file, string $source): void
    {
        $directory = \dirname($file);
        // If this fails, opening the file fails too, unless another process has created the directory meanwhile.
        if (!is_dir($directory)) {
            mkdir($directory, 0o777, true);
        }

        // "x" never opens a file that has appeared meanwhile.
        $handle = fopen($file, 'x');
        if ($handle === false) {
            throw new RuntimeException('The file ' . $file . ' could not be created.');
        }
        $written = fwrite($handle, $source);
        fclose($handle);
        if ($written !== \strlen($source)) {
            unlink($file);

            throw new RuntimeException('The file ' . $file . ' could not be written.');
        }
    }
}
