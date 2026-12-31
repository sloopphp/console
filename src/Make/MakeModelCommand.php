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
 * Creates a class for the rows of a query: `jib make:model`.
 *
 * Result::toObjects() of sloopphp/framework gives each column to the parameter of the same name.
 */
#[Command('Create a model')]
final readonly class MakeModelCommand
{
    /**
     * Create the file.
     *
     * @param  Output           $out     Output for the path of the file
     * @param  Project          $project Where the application is
     * @param  string           $name    Name of the model
     * @param  list<string>     $columns Columns as name:type or name:type:null
     * @return CommandResult    With the path of the file, from the root of the application, as "files", or an error if the model cannot be created
     * @throws RuntimeException If the file cannot be written, or PHP cannot be started to check it
     * @throws TypeError        If the output has been closed. The file is there then
     * @throws WriteException   If the output does not take the path. The file is there then
     */
    public function run(
        Output $out,
        Project $project,
        #[Argument('Name of the model, such as User or Admin/User')]
        string $name,
        #[Argument('Columns as name:type, or name:type:null if they can be null, such as id:int order_id:int note:string:null')]
        array $columns,
    ): CommandResult {
        try {
            $parsed = array_map(ModelColumn::parse(...), $columns);
        } catch (RefusedException $exception) {
            return CommandResult::error($exception->getMessage());
        }

        return new ClassFile('Models')->create($out, $project, $name, static fn (string $class): string => self::source($class, $parsed));
    }

    /**
     * Write the source of the class.
     *
     * A column whose name is not in camelCase has a property of its own, which the constructor fills.
     *
     * @param  string            $class   Name of the class
     * @param  list<ModelColumn> $columns Columns of the model
     * @return string
     */
    private static function source(string $class, array $columns): string
    {
        $imports    = [];
        $properties = '';
        $parameters = '';
        $copies     = [];
        foreach ($columns as $column) {
            if ($column->import !== null) {
                $imports[$column->import] = 'use ' . $column->import . ";\n";
            }
            if ($column->name === $column->property) {
                $parameters .= '        public ' . $column->type . ' $' . $column->name . ",\n";

                continue;
            }
            $copies[$column->property] = $column->name;

            $properties .= '    public ' . $column->type . ' $' . $column->property . ";\n\n";
            $parameters .= '        ' . $column->type . ' $' . $column->name . ",\n";
        }
        ksort($imports);

        return implode('', $imports) . ($imports === [] ? '' : "\n")
            . 'final readonly class ' . $class . "\n{\n" . $properties
            . "    public function __construct(\n" . $parameters . "    ) {\n" . self::assignments($copies) . "    }\n}\n";
    }

    /**
     * Write the lines of the constructor that fill properties.
     *
     * @param  array<string, string> $copies Parameters by the property that each one fills
     * @return string
     */
    private static function assignments(array $copies): string
    {
        if ($copies === []) {
            return '';
        }
        $width = max(array_map(\strlen(...), array_keys($copies)));
        $lines = '';
        foreach ($copies as $property => $parameter) {
            $lines .= '        $this->' . str_pad($property, $width) . ' = $' . $parameter . ";\n";
        }

        return $lines;
    }
}
