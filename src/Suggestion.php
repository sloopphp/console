<?php

declare(strict_types=1);

namespace Sloop\Console;

/**
 * Suggests names that look like a mistyped one.
 *
 * @internal Used for commands and options.
 */
final class Suggestion
{
    /**
     * Characters of the typed name for each edit that is allowed.
     *
     * @var int
     */
    private const int CHARACTERS_PER_EDIT = 3;

    /**
     * The most names that are suggested.
     *
     * @var int
     */
    private const int MAX_NAMES = 3;

    /**
     * Write a sentence that names the closest names.
     *
     * @param  string       $typed  Name as it was typed
     * @param  list<string> $names  Names that exist
     * @param  string       $prefix What to write before each name
     * @return string       Sentence with a space before it, or an empty string if no name is close
     */
    public static function sentence(string $typed, array $names, string $prefix = ''): string
    {
        $edits = [];
        foreach ($names as $name) {
            $edits[$name] = levenshtein($typed, $name);
        }
        if ($edits === [] || min($edits) > max(1, intdiv(\strlen($typed), self::CHARACTERS_PER_EDIT))) {
            return '';
        }

        return ' Did you mean "' . $prefix . implode('" or "' . $prefix, \array_slice(array_keys($edits, min($edits), true), 0, self::MAX_NAMES)) . '"?';
    }
}
