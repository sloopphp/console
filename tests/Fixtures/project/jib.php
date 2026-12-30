<?php

declare(strict_types=1);

use Composer\Autoload\ClassLoader;
use Psr\Container\ContainerInterface;
use Sloop\Console\Console;

// Stands for the file of a tool in an application whose packages are in deps/ instead of vendor/.
require __DIR__ . '/../../../vendor/autoload.php';
$loader = new ClassLoader(__DIR__ . '/deps');
$loader->addPsr4('Sloop\\Console\\', __DIR__ . '/../../../src');
$loader->addPsr4('Acme\\', __DIR__ . '/deps/acme/tools/src');
$loader->register(true);

$tool = basename($argv[0] ?? '', '.php');
if ($tool === 'workshop') {
    spl_autoload_register(static function (string $class): void {
        echo str_starts_with($class, 'Acme\\') ? 'Loading ' . $class . "\n" : '';
    }, prepend: true);
}

// What an application may do that Console must cope with.
ini_set('display_errors', '1');
register_shutdown_function(static function (): void {
    fwrite(STDERR, "shutdown of the application\n");
});

exit(new Console($tool, __DIR__, static fn (): ContainerInterface => throw new RuntimeException('The application is broken.'))->run($argv ?? []));
