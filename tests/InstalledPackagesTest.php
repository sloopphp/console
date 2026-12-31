<?php

declare(strict_types=1);

namespace Sloop\Console\Tests;

use Composer\Autoload\ClassLoader;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Sloop\Console\InstalledPackages;

final class InstalledPackagesTest extends TestCase
{
    public function testFileIsNextToTheAutoloaderThatLoadsThisPackage(): void
    {
        $other = new ClassLoader('/other');
        $other->register(true);
        try {
            self::assertSame(realpath(__DIR__ . '/../vendor/composer/installed.json'), realpath(InstalledPackages::file()));
        } finally {
            $other->unregister();
        }
    }

    public function testNoAutoloaderIsAnError(): void
    {
        // Loads the class while there are autoloaders.
        InstalledPackages::file();
        $loaders = ClassLoader::getRegisteredLoaders();
        foreach ($loaders as $loader) {
            $loader->unregister();
        }
        try {
            $message = InstalledPackages::file();
        } catch (RuntimeException $exception) {
            $message = $exception->getMessage();
        } finally {
            foreach ($loaders as $loader) {
                $loader->register(true);
            }
        }

        self::assertSame('Cannot find the installed packages: no autoloader of Composer loads ' . InstalledPackages::class . '.', $message);
    }
}
