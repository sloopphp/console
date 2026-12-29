<?php

declare(strict_types=1);

namespace Sloop\Console;

/**
 * What the text of an argument or an option is turned into.
 *
 * @internal Used by Parameter.
 */
enum ParameterType: string
{
    /**
     * The text as it is.
     */
    case Text = 'string';

    /**
     * A whole number.
     */
    case Integer = 'int';

    /**
     * An option that is there or not.
     */
    case Flag = 'bool';

    /**
     * All the texts, as a list.
     */
    case TextList = 'list';

    /**
     * A case of an enum, by its value.
     */
    case Enumeration = 'enum';
}
