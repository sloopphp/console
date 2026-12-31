<?php

declare(strict_types=1);

namespace Sloop\Console\Tests\Fixtures;

/**
 * File system of an application, on which a class can be created, but takes no data.
 */
final class FullDisk
{
    public const string ROOT = 'sloop-full-disk://root';

    private const string MANIFEST = '{"autoload":{"psr-4":{"App\\\\":"src/"}}}';

    /**
     * @var list<string>
     */
    public static array $opened = [];

    /**
     * @var list<string>
     */
    public static array $deleted = [];

    /**
     * Set by PHP.
     *
     * @var resource|null
     */
    public mixed $context = null;

    private bool $read = false;

    public static function mount(): void
    {
        self::$opened  = [];
        self::$deleted = [];
        stream_wrapper_register('sloop-full-disk', self::class);
    }

    public static function unmount(): void
    {
        stream_wrapper_unregister('sloop-full-disk');
    }

    public function mkdir(string $path): bool
    {
        return true;
    }

    public function stream_open(string $path): bool
    {
        if (!str_ends_with($path, 'composer.json')) {
            self::$opened[] = $path;
        }

        return true;
    }

    /**
     * @return array<string, int>
     */
    public function stream_stat(): array
    {
        return [];
    }

    public function stream_read(int $length): string
    {
        $data       = $this->read ? '' : self::MANIFEST;
        $this->read = true;

        return $data;
    }

    public function stream_eof(): bool
    {
        return $this->read;
    }

    public function stream_write(string $data): int
    {
        return 0;
    }

    public function stream_close(): void
    {
    }

    /**
     * @return array<string, int>|false
     */
    public function url_stat(string $path): array|false
    {
        return str_ends_with($path, 'composer.json') ? ['mode' => 0o100644, 'size' => \strlen(self::MANIFEST)] : false;
    }

    public function unlink(string $path): bool
    {
        self::$deleted[] = $path;

        return true;
    }
}
