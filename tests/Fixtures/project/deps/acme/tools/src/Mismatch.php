<?php

declare(strict_types=1);

namespace Acme;

// PHP ends with a fatal error that nobody can catch when it loads this class. Declared by eval() so that
// the tools that read the tests do not stop at it.
eval('namespace Acme; interface TakesInt { public function take(int $x): void; } final class Mismatch implements TakesInt { public function take(): void {} }');
