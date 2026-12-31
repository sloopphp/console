<?php

declare(strict_types=1);

namespace Sloop\Console;

use BackedEnum;
use RuntimeException;
use Sloop\Terminal\Output;
use Sloop\Terminal\WriteException;
use TypeError;

/**
 * Shows how to use a command.
 *
 * @internal Used by Runner.
 */
final readonly class Help
{
    /**
     * Prepare the help of a command.
     *
     * @param string           $tool    Name of the tool, such as jib
     * @param string           $name    Name of the command
     * @param CommandSignature $command What the command declares
     */
    public function __construct(private string $tool, private string $name, private CommandSignature $command)
    {
    }

    /**
     * Write the help for people.
     *
     * @param  Output           $output Output to write to
     * @return void
     * @throws RuntimeException If PCRE fails on a text
     * @throws TypeError        If the output has been closed
     * @throws WriteException   If the output does not take the help
     */
    public function write(Output $output): void
    {
        $output->line($this->command->description);
        $output->line();
        $output->line($this->usage());

        $arguments = [];
        foreach ($this->command->arguments() as $argument) {
            $arguments[] = [$argument->name, self::explained($argument)];
        }
        if ($arguments !== []) {
            $output->line();
            $output->table(['Argument', 'Description'], $arguments);
        }

        $options = [];
        foreach ($this->command->options() as $option) {
            $options[] = [self::form($option), self::explained($option)];
        }
        $output->line();
        self::writeOptions($output, $options);
    }

    /**
     * Write a table of options that ends with those of every command.
     *
     * @param  Output             $output  Output to write to
     * @param  list<list<string>> $options Rows for the options of the command
     * @return void
     * @throws RuntimeException   If PCRE fails on a text
     * @throws TypeError          If the output has been closed
     * @throws WriteException     If the output does not take the table
     */
    public static function writeOptions(Output $output, array $options): void
    {
        foreach (GlobalFlags::DESCRIPTIONS as $name => $description) {
            $options[] = ['--' . $name, $description];
        }
        $output->table(['Option', 'Description'], $options);
    }

    /**
     * Write the command line in one line.
     *
     * @return string
     */
    public function usage(): string
    {
        $line = 'Usage: ' . $this->tool . ' ' . $this->name;
        foreach ($this->command->arguments() as $argument) {
            $form  = '<' . $argument->name . '>' . ($argument->type === ParameterType::TextList ? '...' : '');
            $line .= ' ' . ($argument->required ? $form : '[' . $form . ']');
        }
        foreach ($this->command->options() as $option) {
            $line .= $option->required ? ' ' . self::form($option) : '';
        }

        return $line . ' [options]';
    }

    /**
     * Give the help as data for JSON.
     *
     * @return array{name: string, description: string, arguments: list<array<string, mixed>>, options: list<array<string, mixed>>}
     */
    public function data(): array
    {
        return [
            'name'        => $this->name,
            'description' => $this->command->description,
            'arguments'   => array_map(self::parameterData(...), $this->command->arguments()),
            'options'     => array_map(self::parameterData(...), $this->command->options()),
        ];
    }

    /**
     * Give an argument or an option as data for JSON.
     *
     * @param  Parameter            $parameter Argument or option
     * @return array<string, mixed>
     */
    private static function parameterData(Parameter $parameter): array
    {
        $data = [
            'name'        => $parameter->name,
            'description' => $parameter->description,
            'type'        => $parameter->type->value,
            'required'    => $parameter->required,
        ];
        if ($parameter->enum !== null) {
            $data['values'] = $parameter->choices();
        }
        if (!$parameter->required) {
            $data['default'] = $parameter->default;
        }

        return $data;
    }

    /**
     * Write an option the way it is given.
     *
     * @param  Parameter $option Option to write
     * @return string
     */
    private static function form(Parameter $option): string
    {
        return '--' . $option->name . match ($option->type) {
            ParameterType::Flag     => '',
            ParameterType::TextList => '=<string>...',
            default                 => $option->takesInteger() ? '=<int>' : '=<string>',
        };
    }

    /**
     * Write the description with the values that can be given and the default.
     *
     * @param  Parameter $parameter Argument or option
     * @return string
     */
    private static function explained(Parameter $parameter): string
    {
        $notes = [];
        if ($parameter->enum !== null) {
            $notes[] = 'one of ' . implode(', ', $parameter->choices());
        }
        $default = $parameter->default instanceof BackedEnum ? $parameter->default->value : $parameter->default;
        if (\is_array($default)) {
            $texts   = array_filter($default, is_string(...));
            $default = $texts === [] ? null : implode(', ', $texts);
        }
        if (\is_string($default) || \is_int($default)) {
            $notes[] = 'default: ' . ($default === '' ? '""' : $default);
        }

        return $parameter->description . ($notes === [] ? '' : ' (' . implode('; ', $notes) . ')');
    }
}
