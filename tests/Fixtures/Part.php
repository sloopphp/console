<?php

declare(strict_types=1);

namespace Sloop\Console\Tests\Fixtures;

use Closure;

final class Part
{
    private ?Closure $self = null;

    public function __construct()
    {
        // Only the garbage collector can destroy an object that refers to itself.
        $this->self = fn (): ?Closure => $this->self;
    }

    public function __destruct()
    {
        echo ', and a part';
    }
}
