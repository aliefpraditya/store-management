<?php

namespace Tests\Unit;

use App\Services\SearchSpellings;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class SearchSpellingsTest extends TestCase
{
    /**
     * @return array<string, array{0: string, 1: list<list<string>>}>
     */
    public static function terms(): array
    {
        return [
            'plain words stay apart' => ['pipa pvc', [['pipa'], ['pvc']]],
            'a mixed fraction with its whole number is one word' => ['pvc 1 1/2', [['1 1/2', '11/2', '1-1/2'], ['pvc']]],
            'a hyphen may join the whole number and the fraction' => ['2-1/2', [['2 1/2', '21/2', '2-1/2']]],
            'a mixed fraction typed run together also reads with the space' => ['11/2', [['11/2', '1 1/2', '1-1/2']]],
            'a plain fraction is left alone' => ['1/2', [['1/2']]],
            'a numerator of zero is not split off' => ['10/2', [['10/2']]],
            'a fraction at least one whole is not split off' => ['33/2', [['33/2']]],
            'a size of several digits and a fraction stay two words' => ['350 1/2', [['350'], ['1/2']]],
            'a decimal comma is also a decimal point' => ['1,5', [['1,5', '1.5']]],
            'a decimal point is also a decimal comma' => ['1.5x2', [['1.5x2', '1,5x2']]],
            'a number without decimals has one spelling' => ['350', [['350']]],
            'a unit run together also reads with the space' => ['20kg', [['20kg', '20 kg']]],
            'a unit typed with the space also reads run together' => ['5 KG', [['5 KG', '5kg', '5 kg']]],
            'a quantity and the other words are separate words' => ['pvc 20 mm', [['20 mm', '20mm'], ['pvc']]],
            'a quantity after a code is still a quantity' => ['ss2050 200cc', [['200cc', '200 cc'], ['ss2050']]],
            'a unit letter that starts another word is not a unit' => ['avian 1 lem', [['avian'], ['1'], ['lem']]],
            'a unit inside a code is not a unit' => ['a1l', [['a1l']]],
            'nothing typed' => ['', []],
        ];
    }

    public function test_a_litre_is_found_whichever_way_the_name_abbreviates_it(): void
    {
        $words = SearchSpellings::ofTerm('1 ltr');

        $this->assertCount(1, $words);
        $this->assertSame('1 ltr', $words[0][0]);
        $this->assertEqualsCanonicalizing(
            ['1 ltr', '1l', '1 l', '1lt', '1 lt', '1ltr', '1liter', '1 liter'],
            $words[0],
        );
    }

    public function test_a_decimal_quantity_is_found_with_a_comma_or_a_point(): void
    {
        $spellings = SearchSpellings::ofTerm('0,8l')[0];

        $this->assertSame('0,8l', $spellings[0]);
        $this->assertContains('0.8 ltr', $spellings);
        $this->assertContains('0,8 lt', $spellings);
    }

    /**
     * @param  list<list<string>>  $expected
     */
    #[DataProvider('terms')]
    public function test_a_size_comes_back_in_every_spelling_a_name_may_use(string $term, array $expected): void
    {
        $this->assertEqualsCanonicalizing($expected, SearchSpellings::ofTerm($term));
    }
}
