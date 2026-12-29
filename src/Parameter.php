<?php

declare(strict_types=1);

namespace Sloop\Console;

use BackedEnum;

/**
 * A parameter of run(), as the command line sees it.
 *
 * @internal Used by CommandSignature.
 */
final readonly class Parameter
{
    /**
     * Describe a parameter.
     *
     * @param ParameterKind                 $kind        Where its value comes from
     * @param string                        $name        Name of the variable, or of the option without the hyphens
     * @param string                        $description Description from the attribute
     * @param ParameterType                 $type        What the text is turned into
     * @param class-string<BackedEnum>|null $enum        Enum of the values, for the type Enumeration
     * @param bool                          $required    Whether it must be on the command line
     * @param mixed                         $default     Value when it is not
     */
    public function __construct(
        public ParameterKind $kind,
        public string $name,
        public string $description = '',
        public ParameterType $type = ParameterType::Text,
        public ?string $enum = null,
        public bool $required = false,
        public mixed $default = null,
    ) {
    }

    /**
     * Name the parameter in a message.
     *
     * @return string
     */
    public function label(): string
    {
        return $this->kind === ParameterKind::Option ? 'option "--' . $this->name . '"' : 'argument "' . $this->name . '"';
    }

    /**
     * List the texts that an enum takes.
     *
     * @return list<string> Empty for other types
     */
    public function choices(): array
    {
        $choices = [];
        foreach ($this->enum === null ? [] : $this->enum::cases() as $case) {
            $choices[] = (string) $case->value;
        }

        return $choices;
    }

    /**
     * Whether the text on the command line must be an integer.
     *
     * @return bool
     */
    public function takesInteger(): bool
    {
        return $this->enum === null ? $this->type === ParameterType::Integer : \is_int($this->enum::cases()[0]->value);
    }

    /**
     * Turn a text from the command line into a value.
     *
     * @param  string                $text Text from the command line
     * @return string|int|BackedEnum
     * @throws UsageException        If the text is not of the type
     */
    public function read(string $text): string|int|BackedEnum
    {
        if ($this->enum !== null) {
            $value = $this->takesInteger() ? self::integer($text) : $text;

            return ($value === null ? null : $this->enum::tryFrom($value))
                ?? throw new UsageException('The ' . $this->label() . ' must be one of ' . implode(', ', $this->choices()) . ', got "' . $text . '".');
        }
        if (!$this->takesInteger()) {
            return $text;
        }

        return self::integer($text)
            ?? throw new UsageException('The ' . $this->label() . ' must be an integer, got "' . $text . '".');
    }

    /**
     * Read an int from a text of the form `-?\d+`, by the same rules as sloopphp/framework.
     *
     * Leading zeros are accepted. A sign `+`, whitespace, a decimal point and a
     * value outside the int range are not.
     *
     * @param  string   $text Text to read
     * @return int|null The int, or null when the text is not an int in that form
     */
    private static function integer(string $text): ?int
    {
        // Leading zeros are stripped outside the pattern: with `0*(\d+)`, a long run of them would take quadratic time.
        if (preg_match('/\A(-?)(\d+)\z/', $text, $matches) !== 1) {
            return null;
        }

        $digits    = ltrim($matches[2], '0');
        $canonical = $digits === '' ? '0' : $matches[1] . $digits;
        $parsed    = (int) $canonical;

        return (string) $parsed === $canonical ? $parsed : null;
    }
}
