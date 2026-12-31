<?php

declare(strict_types=1);

namespace Sloop\Console;

/**
 * The options that every command has.
 *
 * @internal Used by Runner.
 */
final readonly class GlobalFlags
{
    /**
     * Names of the options and what they do.
     *
     * @var array<string, string>
     */
    public const array DESCRIPTIONS = [
        'help'     => 'Show how to use the command',
        'json'     => 'Print the result as JSON and everything else to the error output',
        'color'    => 'Use colors',
        'no-color' => 'Do not use colors',
    ];

    /**
     * Keep what was asked for.
     *
     * @param bool      $help   Whether to show the help instead of running
     * @param bool      $json   Whether to print the result as JSON
     * @param bool|null $colors Whether to use colors, or null to decide from the output and the environment
     */
    private function __construct(public bool $help, public bool $json, public ?bool $colors)
    {
    }

    /**
     * Read the options that were given.
     *
     * @param  list<string>   $given Names of the options that were given
     * @return self
     * @throws UsageException If the options contradict each other
     */
    public static function of(array $given): self
    {
        if (\in_array('color', $given, true) && \in_array('no-color', $given, true)) {
            throw new UsageException('The options "--color" and "--no-color" contradict each other.');
        }

        return self::create($given);
    }

    /**
     * Look for the options in a line that may be wrong, to report an error the way that was asked for.
     *
     * The value of an option can look like one of them, so this is a guess while the command is unknown.
     *
     * @param  list<string> $words     Words of the command line, without the name of the tool
     * @param  list<string> $withValue Names of the options of the command that take the next word
     * @return self
     */
    public static function guess(array $words, array $withValue = []): self
    {
        $given   = [];
        $isValue = false;
        foreach ($words as $word) {
            if ($isValue) {
                $isValue = false;
                continue;
            }
            if ($word === '--') {
                break;
            }
            if (str_starts_with($word, '--')) {
                $given[] = substr($word, 2);
                $isValue = \in_array(substr($word, 2), $withValue, true);
            }
        }

        return self::create($given);
    }

    /**
     * Create the flags.
     *
     * @param  list<string> $given Names of the options that were given
     * @return self
     */
    private static function create(array $given): self
    {
        $colors = match (true) {
            \in_array('no-color', $given, true) => false,
            \in_array('color', $given, true)    => true,
            default                             => null,
        };

        return new self(\in_array('help', $given, true), \in_array('json', $given, true), $colors);
    }
}
