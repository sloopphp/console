<?php

declare(strict_types=1);

namespace Sloop\Console\Tests\Fixtures;

enum Tone: string
{
    case Plain  = 'plain';
    case Formal = 'formal';
}
