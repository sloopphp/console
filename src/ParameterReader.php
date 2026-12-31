<?php

declare(strict_types=1);

namespace Sloop\Console;

use BackedEnum;
use ReflectionNamedType;
use ReflectionParameter;
use Sloop\Terminal\Output;

/**
 * Reads how a parameter of run() is declared.
 *
 * @internal Used by CommandSignature.
 */
final class ParameterReader
{
    /**
     * Form of an option name.
     *
     * @var string
     */
    private const string OPTION_NAME = '/\A[a-z][a-z0-9]*(?:-[a-z0-9]+)*\z/';

    /**
     * Read a parameter.
     *
     * @param  ReflectionParameter  $parameter Parameter of run()
     * @return Parameter
     * @throws DeclarationException If it is declared in a way that cannot be filled from the command line
     */
    public static function read(ReflectionParameter $parameter): Parameter
    {
        $argument = ($parameter->getAttributes(Argument::class)[0] ?? null)?->newInstance();
        $option   = ($parameter->getAttributes(Option::class)[0] ?? null)?->newInstance();
        if ($argument !== null && $option !== null) {
            throw self::error($parameter, 'cannot be both an argument and an option.');
        }
        if ($option !== null) {
            return self::fromCommandLine($parameter, ParameterKind::Option, self::optionName($parameter, $option), $option->description);
        }
        if ($argument !== null) {
            return self::fromCommandLine($parameter, ParameterKind::Argument, $parameter->getName(), $argument->description);
        }

        return self::fromApplication($parameter);
    }

    /**
     * Read a parameter that the command line does not fill.
     *
     * @param  ReflectionParameter  $parameter Parameter of run()
     * @return Parameter
     * @throws DeclarationException If it is not one of the two that run() can receive
     */
    private static function fromApplication(ReflectionParameter $parameter): Parameter
    {
        return match (self::typeName($parameter)) {
            Output::class  => new Parameter(ParameterKind::Output, $parameter->getName()),
            Project::class => new Parameter(ParameterKind::Project, $parameter->getName()),
            default        => throw self::error($parameter, 'needs #[Argument] or #[Option], or the type ' . Output::class . ' or ' . Project::class . '. A command receives other objects in its constructor.'),
        };
    }

    /**
     * Read a parameter that is filled from the command line.
     *
     * @param  ReflectionParameter  $parameter   Parameter of run()
     * @param  ParameterKind        $kind        Argument or option
     * @param  string               $name        Name on the command line
     * @param  string               $description Description from the attribute
     * @return Parameter
     * @throws DeclarationException If its type or its default value cannot be used
     */
    private static function fromCommandLine(ReflectionParameter $parameter, ParameterKind $kind, string $name, string $description): Parameter
    {
        [$type, $enum] = self::type($parameter);
        $isFlag        = $type === ParameterType::Flag;
        if ($isFlag && $kind === ParameterKind::Argument) {
            throw self::error($parameter, 'is a bool, which only an option can be.');
        }

        $default = match (true) {
            $parameter->isDefaultValueAvailable() => $parameter->getDefaultValue(),
            $isFlag                               => false,
            default                               => null,
        };
        if ($isFlag && $default !== false) {
            throw self::error($parameter, 'is a bool that is not false by default, so the command line could not change it.');
        }

        return new Parameter(
            $kind,
            $name,
            $description,
            $type,
            $enum,
            !$isFlag && !$parameter->isDefaultValueAvailable() && !$parameter->allowsNull(),
            // An array that can be null is null when it is left out, like the other types.
            $default,
        );
    }

    /**
     * Read the type of a parameter.
     *
     * @param  ReflectionParameter                                 $parameter Parameter of run()
     * @return array{ParameterType, class-string<BackedEnum>|null} Type, and the enum if it is one
     * @throws DeclarationException                                If a text cannot be turned into the type
     */
    private static function type(ReflectionParameter $parameter): array
    {
        $name = self::typeName($parameter);
        if (is_subclass_of($name, BackedEnum::class)) {
            if ($name::cases() === []) {
                throw self::error($parameter, 'is of the enum ' . $name . ', which has no cases.');
            }

            return [ParameterType::Enumeration, $name];
        }

        return match ($name) {
            'string' => [ParameterType::Text, null],
            'int'    => [ParameterType::Integer, null],
            'bool'   => [ParameterType::Flag, null],
            'array'  => [ParameterType::TextList, null],
            default  => throw self::error($parameter, 'must be a string, an int, a bool, an array or an enum with values.'),
        };
    }

    /**
     * Name the type of a parameter that takes one value of one type.
     *
     * @param  ReflectionParameter $parameter Parameter of run()
     * @return string              Name, or an empty string for another parameter
     */
    private static function typeName(ReflectionParameter $parameter): string
    {
        $type = $parameter->getType();

        return $type instanceof ReflectionNamedType && !$parameter->isVariadic() ? $type->getName() : '';
    }

    /**
     * Check the name of an option.
     *
     * @param  ReflectionParameter  $parameter Parameter of run()
     * @param  Option               $option    Attribute of the parameter
     * @return string
     * @throws DeclarationException If the name cannot be used
     */
    private static function optionName(ReflectionParameter $parameter, Option $option): string
    {
        if (preg_match(self::OPTION_NAME, $option->name) !== 1) {
            throw self::error($parameter, 'has the option name "' . $option->name . '". A name is made of lower-case letters, digits and single hyphens, and starts with a letter.');
        }
        if (isset(GlobalFlags::DESCRIPTIONS[$option->name])) {
            throw self::error($parameter, 'has the option name "' . $option->name . '", which every command already has.');
        }

        return $option->name;
    }

    /**
     * Create the exception for a parameter.
     *
     * @param  ReflectionParameter  $parameter Parameter of run()
     * @param  string               $problem   What is wrong with it
     * @return DeclarationException Exception to throw
     */
    private static function error(ReflectionParameter $parameter, string $problem): DeclarationException
    {
        return new DeclarationException('The parameter $' . $parameter->getName() . ' of run() ' . $problem);
    }
}
