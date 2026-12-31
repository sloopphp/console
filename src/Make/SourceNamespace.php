<?php

declare(strict_types=1);

namespace Sloop\Console\Make;

use JsonException;

/**
 * Finds the namespace of the application in its composer.json.
 *
 * @internal Not part of the public API. It may change without notice.
 */
final class SourceNamespace
{
    /**
     * Directory of the code of the application, from its root.
     *
     * @var string
     */
    public const string DIRECTORY = 'src';

    /**
     * Find the namespace that Composer loads from src/.
     *
     * @param  string           $basePath Root of the application
     * @return string           Without a backslash at the end. Empty if the classes have no namespace
     * @throws RefusedException If composer.json cannot be read, or does not name exactly one
     */
    public static function find(string $basePath): string
    {
        $found = [];
        foreach (self::prefixes($basePath . \DIRECTORY_SEPARATOR . 'composer.json') as $prefix => $directories) {
            foreach (\is_array($directories) ? $directories : [$directories] as $directory) {
                if (\is_string($directory) && preg_match('~\A(?:\./)*' . self::DIRECTORY . '/*\z~', $directory) === 1) {
                    $found[$prefix] = rtrim((string) $prefix, '\\');
                }
            }
        }
        if ($found === []) {
            throw new RefusedException('No namespace is loaded from ' . self::DIRECTORY . '/. Add one to autoload.psr-4 in composer.json, such as "App\\\\": "src/".');
        }
        if (\count($found) > 1) {
            throw new RefusedException('More than one namespace is loaded from ' . self::DIRECTORY . '/ in composer.json: "' . implode('" and "', $found) . '". Leave one of them.');
        }

        return array_first($found);
    }

    /**
     * Read autoload.psr-4.
     *
     * @param  string                  $file Path of composer.json
     * @return array<array-key, mixed> Directories by the prefix of the namespace
     * @throws RefusedException        If the file is not there or is not JSON
     */
    private static function prefixes(string $file): array
    {
        $json = is_file($file) ? file_get_contents($file) : false;
        if ($json === false) {
            throw new RefusedException('Cannot read ' . $file . ', which names the namespace of the application.');
        }

        try {
            $manifest = json_decode($json, true, flags: \JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new RefusedException('Cannot read ' . $file . ' as JSON: ' . $exception->getMessage() . '.', previous: $exception);
        }
        $autoload = \is_array($manifest) ? $manifest['autoload'] ?? null : null;
        $prefixes = \is_array($autoload) ? $autoload['psr-4'] ?? null : null;

        return \is_array($prefixes) ? $prefixes : [];
    }
}
