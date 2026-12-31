<?php

declare(strict_types=1);

namespace Sloop\Console;

/**
 * Where the value of a parameter of run() comes from.
 *
 * @internal Used by Parameter.
 */
enum ParameterKind
{
    /**
     * The output for people.
     */
    case Output;

    /**
     * The place of the application.
     */
    case Project;

    /**
     * An argument on the command line.
     */
    case Argument;

    /**
     * An option on the command line.
     */
    case Option;
}
