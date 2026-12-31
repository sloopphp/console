<?php

declare(strict_types=1);

namespace Sloop\Console\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Sloop\Console\Suggestion;

final class SuggestionTest extends TestCase
{
    /**
     * @param list<string> $names
     */
    #[DataProvider('names')]
    public function testClosestNamesAreSuggested(string $typed, array $names, string $sentence): void
    {
        self::assertSame($sentence, Suggestion::sentence($typed, $names, '--'));
    }

    /**
     * @return iterable<string, array{string, list<string>, string}>
     */
    public static function names(): iterable
    {
        yield 'all that are equally close' => ['loud', ['load', 'long', 'laud'], ' Did you mean "--load" or "--laud"?'];
        yield 'at most three' => ['aa', ['ab', 'ac', 'ad', 'ae'], ' Did you mean "--ab" or "--ac" or "--ad"?'];
        yield 'one edit in a short name' => ['us', ['up'], ' Did you mean "--up"?'];
        yield 'two edits in five characters' => ['abcde', ['abcxy'], ''];
        yield 'two edits in six characters' => ['abcdef', ['abcdxy'], ' Did you mean "--abcdxy"?'];
        yield 'nothing to suggest' => ['loud', [], ''];
    }
}
