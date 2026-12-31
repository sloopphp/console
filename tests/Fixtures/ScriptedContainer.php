<?php

declare(strict_types=1);

namespace Sloop\Console\Tests\Fixtures;

use Psr\Container\ContainerInterface;

final class ScriptedContainer implements ContainerInterface
{
    /**
     * @var list<string>
     */
    public array $asked = [];

    public function __construct(private readonly mixed $entry)
    {
    }

    public function get(string $id): mixed
    {
        $this->asked[] = $id;

        return $this->entry;
    }

    public function has(string $id): bool
    {
        return true;
    }
}
