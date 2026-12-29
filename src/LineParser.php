<?php

declare(strict_types=1);

namespace Sloop\Console;

/**
 * Reads the words of a command line.
 *
 * Options can be anywhere before a word "--", after which everything is an argument.
 *
 * @internal Used by Runner.
 */
final class LineParser
{
    /**
     * Options that every command has and that were given.
     *
     * @var list<string>
     */
    private array $global = [];

    /**
     * Words that are not options, in order.
     *
     * @var list<string>
     */
    private array $arguments = [];

    /**
     * Values of the options that were given, under Parameter::label().
     *
     * @var array<string, mixed>
     */
    private array $values = [];

    /**
     * Values of the options that can be repeated, under Parameter::label().
     *
     * Apart from the others, so that adding one does not copy those before it.
     *
     * @var array<string, list<mixed>>
     */
    private array $lists = [];

    /**
     * Prepare to read the words.
     *
     * @param array<string, Parameter> $options Options of the command, by name
     */
    private function __construct(private readonly array $options)
    {
    }

    /**
     * Take the name of the command out of the words.
     *
     * @param  list<string>                     $words Words of the command line, without the name of the tool
     * @return array{string|null, list<string>} Name, or null if there is none, and the other words
     * @throws UsageException                   If an option that only a command could have comes before the name
     */
    public static function splitName(array $words): array
    {
        foreach ($words as $position => $word) {
            // After "--", the next word is the name although it may start with a hyphen.
            if ($word === '--') {
                $name = $words[$position + 1] ?? null;
                array_splice($words, $position + 1, 1);

                return [$name, $words];
            }
            if (!self::isOption($word)) {
                array_splice($words, $position, 1);

                return [$word, $words];
            }
            // Refuses what is not an option of every command.
            new self([])->readOption([$word], 0);
        }

        return [null, $words];
    }

    /**
     * Read the words of a command line without a command.
     *
     * @param  list<string>   $words Words, without the name of the tool
     * @return GlobalFlags
     * @throws UsageException If there is anything but options that every command has
     */
    public static function flags(array $words): GlobalFlags
    {
        $parser = new self([]);
        $parser->read($words);

        return GlobalFlags::of($parser->global);
    }

    /**
     * Read the words for a command.
     *
     * @param  CommandSignature $command Command to run
     * @param  list<string>     $words   Words, without the names of the tool and of the command
     * @return ParsedLine
     * @throws UsageException   If they do not fit the command
     */
    public static function parse(CommandSignature $command, array $words): ParsedLine
    {
        $parser = new self(array_column($command->options(), null, 'name'));
        $parser->read($words);
        $flags = GlobalFlags::of($parser->global);

        $parser->assignArguments($command->arguments());
        $values = [...$parser->values, ...$parser->lists];
        foreach ([...$command->arguments(), ...$command->options()] as $parameter) {
            if ($parameter->required && !\array_key_exists($parameter->label(), $values)) {
                throw new UsageException('The ' . $parameter->label() . ' is missing.');
            }
        }

        return new ParsedLine($flags, $values);
    }

    /**
     * Whether a word is an option rather than an argument.
     *
     * @param  string $word Word before "--"
     * @return bool
     */
    private static function isOption(string $word): bool
    {
        // A single hyphen is an argument (POSIX, Utility Syntax Guideline 13).
        return $word !== '-' && str_starts_with($word, '-');
    }

    /**
     * Sort the words into options and arguments.
     *
     * @param  list<string>   $words Words to read
     * @return void
     * @throws UsageException If an option is wrong
     */
    private function read(array $words): void
    {
        for ($position = 0; $position < \count($words); $position++) {
            if ($words[$position] === '--') {
                array_push($this->arguments, ...\array_slice($words, $position + 1));

                return;
            }
            if (self::isOption($words[$position])) {
                $position = $this->readOption($words, $position);
            } else {
                $this->arguments[] = $words[$position];
            }
        }
    }

    /**
     * Read an option and its value.
     *
     * @param  list<string>   $words    Words of the command line
     * @param  int            $position Position of the option
     * @return int            Position of the last word that was read
     * @throws UsageException If there is no such option or its value is wrong
     */
    private function readOption(array $words, int $position): int
    {
        $word = $words[$position];
        if (!str_starts_with($word, '--')) {
            throw new UsageException('There is no option "' . $word . '". Options start with two hyphens. Write an argument that starts with a hyphen after "--".');
        }

        $parts    = explode('=', substr($word, 2), 2);
        $name     = $parts[0];
        $text     = $parts[1] ?? null;
        $isGlobal = isset(GlobalFlags::DESCRIPTIONS[$name]);
        $option   = $this->options[$name] ?? null;
        if ($option === null && !$isGlobal) {
            $names = [...array_keys($this->options), ...array_keys(GlobalFlags::DESCRIPTIONS)];

            throw new UsageException('There is no option "--' . $name . '".' . Suggestion::sentence($name, $names, '--'));
        }

        if ($option === null || $option->type === ParameterType::Flag) {
            if ($text !== null) {
                throw new UsageException('The option "--' . $name . '" takes no value.');
            }
            if ($option === null) {
                $this->global[] = $name;
            } else {
                $this->values[$option->label()] = true;
            }

            return $position;
        }

        if ($text === null) {
            $position++;
            $text = $words[$position] ?? throw new UsageException('The option "--' . $name . '" needs a value.');
        }
        $this->setOption($option, $text);

        return $position;
    }

    /**
     * Keep the value of an option.
     *
     * @param  Parameter      $option Option that was given
     * @param  string         $text   Its value on the command line
     * @return void
     * @throws UsageException If the value is not of the type, or another one was given before
     */
    private function setOption(Parameter $option, string $text): void
    {
        $label = $option->label();
        $value = $option->read($text);
        if ($option->type === ParameterType::TextList) {
            $this->lists[$label][] = $value;

            return;
        }
        if (($this->values[$label] ?? $value) !== $value) {
            throw new UsageException('The ' . $label . ' is given twice with different values.');
        }
        $this->values[$label] = $value;
    }

    /**
     * Give the words that are not options to the arguments, by position.
     *
     * @param  list<Parameter> $parameters Arguments of the command, in order
     * @return void
     * @throws UsageException  If a word is not of the type, or there are too many
     */
    private function assignArguments(array $parameters): void
    {
        foreach ($this->arguments as $position => $text) {
            $parameter = $parameters[$position] ?? throw new UsageException('There is one argument too many: "' . $text . '".');
            if ($parameter->type === ParameterType::TextList) {
                $this->values[$parameter->label()] = \array_slice($this->arguments, $position);

                return;
            }
            $this->values[$parameter->label()] = $parameter->read($text);
        }
    }
}
