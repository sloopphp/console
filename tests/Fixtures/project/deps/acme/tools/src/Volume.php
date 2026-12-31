<?php

declare(strict_types=1);

namespace Acme;

enum Volume: string
{
    case Low  = 'low';
    case High = 'high';
}
