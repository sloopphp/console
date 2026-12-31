<?php

declare(strict_types=1);

namespace Sloop\Console\Make;

use RuntimeException;

/**
 * Says why a class is not created. Its message is for the person who asked for the class.
 *
 * @internal Not part of the public API. It may change without notice.
 */
final class RefusedException extends RuntimeException
{
}
