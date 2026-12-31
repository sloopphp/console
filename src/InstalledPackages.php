<?php

declare(strict_types=1);

namespace Sloop\Console;

use Composer\Autoload\ClassLoader;
use RuntimeException;

/**
 * Finds what Composer wrote about the installed packages.
 *
 * @internal Used by Runner.
 */
final class InstalledPackages
{
    /**
     * Find installed.json next to the autoloader that loads this package.
     *
     * The directory is asked for rather than assumed, as an application can move
     * it with "vendor-dir".
     *
     * @return string           Path to the file
     * @throws RuntimeException If no autoloader of Composer loads this package
     */
    public static function file(): string
    {
        foreach (ClassLoader::getRegisteredLoaders() as $vendor => $loader) {
            if ($loader->findFile(self::class) !== false) {
                return $vendor . '/composer/installed.json';
            }
        }

        throw new RuntimeException('Cannot find the installed packages: no autoloader of Composer loads ' . self::class . '.');
    }
}
