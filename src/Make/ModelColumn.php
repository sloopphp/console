<?php

declare(strict_types=1);

namespace Sloop\Console\Make;

/**
 * A column of a model, as it is written on the command line: name:type or name:type:null.
 *
 * @internal Not part of the public API. It may change without notice.
 */
final readonly class ModelColumn
{
    /**
     * Types of PHP that a value from the database can have, with the namespace of a class or null.
     *
     * @var array<string, string|null>
     */
    private const array TYPES = [
        'int'               => null,
        'float'             => null,
        'string'            => null,
        'bool'              => null,
        'DateTimeImmutable' => '',
        'Number'            => 'BcMath\\',
    ];

    /**
     * Create a column.
     *
     * @param string      $name     Name of the column, which the parameter of the constructor has too
     * @param string      $property Name of the property, in camelCase
     * @param string      $type     Type of the property
     * @param string|null $import   Class to import for the type
     */
    private function __construct(
        public string $name,
        public string $property,
        public string $type,
        public ?string $import,
    ) {
    }

    /**
     * Read a column.
     *
     * @param  string           $text Text from the command line
     * @return self
     * @throws RefusedException If the name or the type cannot be used
     */
    public static function parse(string $text): self
    {
        if (preg_match('/\A([a-z][A-Za-z0-9]*|[a-z][a-z0-9]*(?:_[a-z0-9]+)+):([A-Za-z]+)(:null)?\z/', $text, $parts) !== 1) {
            throw new RefusedException('A column is written as name:type, or name:type:null if it can be null, with a name in snake_case or camelCase, such as order_id:int, got "' . $text . '".');
        }
        [, $name, $type] = $parts;
        if (!\array_key_exists($type, self::TYPES)) {
            throw new RefusedException('The type of the column "' . $name . '" must be one of ' . implode(', ', array_keys(self::TYPES)) . ', got "' . $type . '".');
        }

        return new self(
            $name,
            str_replace('_', '', lcfirst(ucwords($name, '_'))),
            (isset($parts[3]) ? '?' : '') . $type,
            self::TYPES[$type] === null ? null : self::TYPES[$type] . $type,
        );
    }
}
