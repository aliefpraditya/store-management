<?php

namespace Tests\Unit;

use App\Services\LikePattern;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class LikePatternTest extends TestCase
{
    /**
     * @return array<string, array{0: string|null, 1: string}>
     */
    public static function terms(): array
    {
        return [
            'plain word' => ['cat', '%cat%'],
            'percent is escaped' => ['50%', '%50\\%%'],
            'underscore is escaped' => ['a_b', '%a\\_b%'],
            'backslash is escaped' => ['a\\b', '%a\\\\b%'],
            'nothing typed' => [null, '%%'],
        ];
    }

    #[DataProvider('terms')]
    public function test_a_typed_wildcard_is_part_of_the_term(?string $term, string $expected): void
    {
        $this->assertSame($expected, LikePattern::contains($term));
    }

    public function test_a_starts_with_pattern_has_the_wildcard_only_at_the_end_and_escapes_the_typed_ones(): void
    {
        $this->assertSame('pipa%', LikePattern::startsWith('pipa'));
        $this->assertSame('50\\%%', LikePattern::startsWith('50%'));
        $this->assertSame('%', LikePattern::startsWith(null));
    }
}
