<?php

declare(strict_types=1);

namespace Sloop\Console;

use JsonException;
use RuntimeException;

/**
 * Collects the commands of the installed packages and of the application.
 *
 * No class is loaded here, so a command that cannot be loaded does not stop the others.
 *
 * @internal Used by Runner.
 */
final class CommandRegistry
{
    /**
     * Form of a command name: words of lower-case letters, digits and hyphens, with colons between them.
     *
     * @var string
     */
    private const string NAME = '/\A[a-z][a-z0-9]*(?:[-:][a-z0-9]+)*\z/';

    /**
     * Commands under each name.
     *
     * @var array<string, non-empty-list<RegisteredCommand>>
     */
    private array $commands = [];

    /**
     * Packages and files that register each name, whatever they register.
     *
     * @var array<string, non-empty-list<string>>
     */
    private array $sources = [];

    /**
     * Entries that name no command.
     *
     * @var list<BrokenRegistration>
     */
    private array $broken = [];

    /**
     * Collect the commands of a tool.
     *
     * @param  string                  $tool          Name of the tool, such as jib, which is also the key under extra.sloop in a composer.json
     * @param  string                  $installedFile Path to the installed.json of Composer
     * @param  array<array-key, mixed> $commands      Commands of the application, as name => class
     * @throws RuntimeException        If the file cannot be read as the list of the installed packages
     */
    public function __construct(private readonly string $tool, string $installedFile, array $commands)
    {
        foreach (self::packages($installedFile) as $package) {
            if (\is_array($package) && isset($package['extra']) && \is_array($package['extra']) && \array_key_exists('sloop', $package['extra'])) {
                $name = $package['name'] ?? null;
                $this->addPackage(\is_string($name) ? $name : 'a package without a name', $package['extra']['sloop']);
            }
        }
        $this->addTable('the ' . $tool . ' file', $commands);
        ksort($this->commands, SORT_STRING);
        ksort($this->sources, SORT_STRING);
    }

    /**
     * Find the command of a name.
     *
     * @param  string               $name Name from the command line
     * @return RegisteredCommand
     * @throws DeclarationException If the name is registered more than once or its entry is broken
     * @throws UsageException       If there is no such name
     */
    public function find(string $name): RegisteredCommand
    {
        $reasons = [];
        foreach ($this->broken() as $broken) {
            if ($broken->name === $name) {
                $reasons[] = $broken->reason;
            }
        }
        if ($reasons !== []) {
            throw new DeclarationException('The command "' . $name . '" cannot run. ' . implode(' ', array_unique($reasons)));
        }

        // One that is registered more than once is among the broken ones.
        $found = $this->commands[$name] ?? null;
        if ($found !== null) {
            return $found[0];
        }

        throw new UsageException('There is no command "' . $name . '".' . Suggestion::sentence($name, array_keys($this->commands)));
    }

    /**
     * List the commands that have a name of their own, sorted by name.
     *
     * @return list<RegisteredCommand>
     */
    public function commands(): array
    {
        $broken   = array_flip(array_filter(array_column($this->broken(), 'name'), is_string(...)));
        $commands = [];
        foreach ($this->commands as $name => $found) {
            if (!isset($broken[$name])) {
                $commands[] = $found[0];
            }
        }

        return $commands;
    }

    /**
     * List the entries that cannot run, whatever their class is.
     *
     * @return list<BrokenRegistration>
     */
    public function broken(): array
    {
        $broken = $this->broken;
        foreach ($this->sources as $name => $sources) {
            if (\count($sources) > 1) {
                $broken[] = new BrokenRegistration($name, implode(' and ', $sources), 'It is registered more than once: by ' . implode(' and by ', $sources) . '. Register one of the classes under another name in the ' . $this->tool . ' file.');
            }
        }

        return $broken;
    }

    /**
     * Read the installed packages.
     *
     * @param  string                  $file Path to the installed.json of Composer
     * @return array<array-key, mixed>
     * @throws RuntimeException        If the file cannot be read as the list of the installed packages
     */
    private static function packages(string $file): array
    {
        $json = is_file($file) ? file_get_contents($file) : false;
        if ($json === false) {
            throw new RuntimeException('Cannot read ' . $file . '. Run "composer install".');
        }

        try {
            $installed = json_decode($json, true, flags: \JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new RuntimeException('Cannot read ' . $file . ' as JSON: ' . $exception->getMessage() . '. Run "composer install".', previous: $exception);
        }
        if (!\is_array($installed) || !isset($installed['packages']) || !\is_array($installed['packages'])) {
            throw new RuntimeException('There is no list of packages in ' . $file . '. Composer 2 writes one.');
        }

        return $installed['packages'];
    }

    /**
     * Add the commands of a package.
     *
     * @param  string $package Name of the package
     * @param  mixed  $sloop   Value of extra.sloop in its composer.json
     * @return void
     */
    private function addPackage(string $package, mixed $sloop): void
    {
        if (!\is_array($sloop)) {
            $this->broken[] = new BrokenRegistration(null, $package, 'Its extra.sloop must be a table, got ' . get_debug_type($sloop) . '.');

            return;
        }
        if (!\array_key_exists($this->tool, $sloop)) {
            return;
        }

        $table = $sloop[$this->tool];
        if (!\is_array($table)) {
            $this->broken[] = new BrokenRegistration(null, $package, 'Its extra.sloop.' . $this->tool . ' must be a table of name => class, got ' . get_debug_type($table) . '.');

            return;
        }
        $this->addTable($package, $table);
    }

    /**
     * Add the commands of a table.
     *
     * @param  string                  $source Package or file that has the table
     * @param  array<array-key, mixed> $table  Commands as name => class
     * @return void
     */
    private function addTable(string $source, array $table): void
    {
        foreach ($table as $name => $class) {
            $name = (string) $name;
            if (preg_match(self::NAME, $name) !== 1) {
                $this->broken[] = new BrokenRegistration($name, $source, 'A name is made of lower-case letters, digits, "-" and ":", and starts with a letter.');

                continue;
            }

            $this->sources[$name][] = $source;
            if (!\is_string($class)) {
                $this->broken[] = new BrokenRegistration($name, $source, 'Its class must be a string, got ' . get_debug_type($class) . '.');
            } else {
                $this->commands[$name][] = new RegisteredCommand($name, $class, $source);
            }
        }
    }
}
