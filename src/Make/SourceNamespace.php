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
     * Form of a namespace, or nothing.
     *
     * @var string
     */
    private const string NAME = '~\A(?:(?:\A|\\\\)[a-z_\x80-\xff][a-z0-9_\x80-\xff]*)*\z~i';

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
                    $found[$prefix] = self::withoutSeparator((string) $prefix);
                }
            }
        }
        if ($found === []) {
            throw new RefusedException('No namespace is loaded from ' . self::DIRECTORY . '/. Add one to autoload.psr-4 in composer.json, such as "App\\\\": "src/".');
        }
        if (\count($found) > 1) {
            throw new RefusedException('More than one namespace is loaded from ' . self::DIRECTORY . '/ in composer.json: "' . implode('" and "', $found) . '". Leave one of them.');
        }

        $namespace = array_first($found);
        if (preg_match(self::NAME, $namespace) !== 1) {
            throw new RefusedException('"' . $namespace . '" in autoload.psr-4 of composer.json is not the name of a namespace.');
        }

        return $namespace;
    }

    /**
     * Take the backslash that ends a prefix away.
     *
     * Only one: a second one is a mistake, which the form of a namespace then shows.
     *
     * @param  string $prefix Key of autoload.psr-4
     * @return string
     */
    private static function withoutSeparator(string $prefix): string
    {
        return str_ends_with($prefix, '\\') ? substr($prefix, 0, -1) : $prefix;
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
