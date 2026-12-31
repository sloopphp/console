<?php

declare(strict_types=1);

namespace Sloop\Console;

use ReflectionClass;
use ReflectionNamedType;
use Throwable;

/**
 * What a command class declares: its description and the parameters of run().
 *
 * @internal Used by Runner.
 */
final readonly class CommandSignature
{
    /**
     * Keep what was read.
     *
     * @param class-string    $class            Class of the command
     * @param string          $description      Description from the attribute
     * @param list<Parameter> $parameters       Parameters of run(), in order
     * @param bool            $needsApplication Whether the constructor takes something from the container of the application
     */
    private function __construct(
        public string $class,
        public string $description,
        public array $parameters,
        public bool $needsApplication,
    ) {
    }

    /**
     * Load a class and read what it declares.
     *
     * @param  string               $class Name of the class
     * @return self
     * @throws DeclarationException If the class cannot be loaded or is not a command
     */
    public static function of(string $class): self
    {
        try {
            return self::read($class);
        } catch (DeclarationException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            // What the file or an attribute of the class throws, such as a ParseError.
            throw new DeclarationException(
                'The class ' . $class . ' cannot be read: ' . $exception->getMessage() . ' (' . $exception->getFile() . ':' . $exception->getLine() . ')',
                previous: $exception,
            );
        }
    }

    /**
     * List the arguments, in order.
     *
     * @return list<Parameter>
     */
    public function arguments(): array
    {
        return $this->ofKind(ParameterKind::Argument);
    }

    /**
     * List the options, in order.
     *
     * @return list<Parameter>
     */
    public function options(): array
    {
        return $this->ofKind(ParameterKind::Option);
    }

    /**
     * Read what a class declares.
     *
     * @param  string               $class Name of the class
     * @return self
     * @throws DeclarationException If there is no such class or it is not a command
     */
    private static function read(string $class): self
    {
        if (!class_exists($class)) {
            throw new DeclarationException('There is no class ' . $class . '.');
        }
        $reflection = new ReflectionClass($class);
        $command    = ($reflection->getAttributes(Command::class)[0] ?? null)?->newInstance();
        if ($command === null) {
            throw new DeclarationException('The class ' . $class . ' has no #[Command] with a description.');
        }
        if (!$reflection->isInstantiable()) {
            throw new DeclarationException('The class ' . $class . ' cannot be created.');
        }

        $constructor = $reflection->getConstructor();

        return new self(
            $reflection->getName(),
            $command->description,
            self::parameters($reflection),
            $constructor !== null && $constructor->getNumberOfParameters() > 0,
        );
    }

    /**
     * Read the parameters of run().
     *
     * @param  ReflectionClass<object> $class Class of the command
     * @return list<Parameter>
     * @throws DeclarationException    If run() is missing or cannot be called from the command line
     */
    private static function parameters(ReflectionClass $class): array
    {
        $run = $class->hasMethod('run') ? $class->getMethod('run') : null;
        if ($run === null || !$run->isPublic()) {
            throw new DeclarationException('The class ' . $class->getName() . ' has no public method run().');
        }
        $return = $run->getReturnType();
        if (!$return instanceof ReflectionNamedType || $return->getName() !== CommandResult::class || $return->allowsNull()) {
            throw new DeclarationException('The method run() of ' . $class->getName() . ' must have the return type ' . CommandResult::class . '.');
        }

        $parameters = array_map(ParameterReader::read(...), $run->getParameters());
        self::requireOrder($parameters);

        return $parameters;
    }

    /**
     * Refuse arguments that could not be told apart by their position, and two options of one name.
     *
     * @param  list<Parameter>      $parameters Parameters of run()
     * @return void
     * @throws DeclarationException If an argument follows one that ends the line, a required one follows an optional one, or a name is used twice
     */
    private static function requireOrder(array $parameters): void
    {
        $last    = null;
        $options = [];
        foreach ($parameters as $parameter) {
            if ($parameter->kind === ParameterKind::Option) {
                if (\in_array($parameter->name, $options, true)) {
                    throw new DeclarationException('Two parameters of run() have the option name "' . $parameter->name . '".');
                }
                $options[] = $parameter->name;
            }
            if ($parameter->kind !== ParameterKind::Argument) {
                continue;
            }
            if ($last?->type === ParameterType::TextList) {
                throw new DeclarationException('The parameter $' . $last->name . ' of run() takes the rest of the arguments, so $' . $parameter->name . ' cannot follow it.');
            }
            if ($parameter->required && $last?->required === false) {
                throw new DeclarationException('The parameter $' . $parameter->name . ' of run() is required, so it cannot follow $' . $last->name . ', which is not.');
            }
            $last = $parameter;
        }
    }

    /**
     * List the parameters of a kind, in order.
     *
     * @param  ParameterKind   $kind Kind to keep
     * @return list<Parameter>
     */
    private function ofKind(ParameterKind $kind): array
    {
        $found = [];
        foreach ($this->parameters as $parameter) {
            if ($parameter->kind === $kind) {
                $found[] = $parameter;
            }
        }

        return $found;
    }
}
