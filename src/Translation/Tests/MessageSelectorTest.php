<?php

namespace Ryra\Core\Translation\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Ryra\Core\Translation\MessageSelector;

class MessageSelectorTest extends TestCase
{
    private function choose(string $message, int|float $count, string $locale = 'en'): string
    {
        return (new MessageSelector())->choose($message, $count, $locale);
    }

    public function test_explicit_segments(): void
    {
        $message = '{0} None|{1} One|[2,4] Few|[5,*] Many';
        $expected = [0 => 'None', 1 => 'One', 2 => 'Few', 3 => 'Few', 4 => 'Few', 5 => 'Many', 1000000 => 'Many'];

        foreach ($expected as $count => $text) {
            $this->assertSame($text, $this->choose($message, $count), "count $count");
        }
    }

    public function test_the_first_matching_segment_wins(): void
    {
        $this->assertSame('A', $this->choose('[0,5] A|{3} B', 3));
    }

    public function test_explicit_segments_do_not_depend_on_the_locale(): void
    {
        foreach (['vi', 'en', 'ru', 'ar'] as $locale) {
            $this->assertSame('Two', $this->choose('{1} One|{2} Two|[3,*] More', 2, $locale));
        }
    }

    public function test_explicit_segments_mixed_with_simple_ones(): void
    {
        $message = '{0} None|:count apple|:count apples';

        $this->assertSame('None', $this->choose($message, 0));
        $this->assertSame(':count apple', $this->choose($message, 1));
        $this->assertSame(':count apples', $this->choose($message, 7));
    }

    public function test_the_last_segment_is_used_when_nothing_matches(): void
    {
        $this->assertSame('Two', $this->choose('{1} One|{2} Two', 9, 'vi'));
        $this->assertSame('Two', $this->choose('{1} One|{2} Two', 9, 'en'));
    }

    public function test_simple_segments(): void
    {
        $this->assertSame('apple', $this->choose(' apple | apples ', 1));
        $this->assertSame('apples', $this->choose(' apple | apples ', 2));
        $this->assertSame('apple', $this->choose('apple|apples', -1));
        $this->assertSame('apples', $this->choose('apple|apples', -2));
        $this->assertSame('only', $this->choose('only', 5));
        $this->assertSame('b', $this->choose('a|b', 5, 'ru'), 'a missing form uses the last segment');
        $this->assertSame('', $this->choose('', 5));
    }

    public function test_region_and_case_of_the_locale_are_ignored(): void
    {
        foreach (['ru', 'ru_RU', 'ru-RU', 'RU'] as $locale) {
            $this->assertSame('few', $this->choose('one|few|many', 3, $locale));
        }
    }

    /**
     * The form index chosen for each count: "count => form".
     */
    public static function pluralForms(): array
    {
        $two = [0 => 1, 1 => 0, 2 => 1, 11 => 1, 21 => 1];
        $slavic = [0 => 2, 1 => 0, 2 => 1, 4 => 1, 5 => 2, 11 => 2, 12 => 2, 14 => 2, 15 => 2, 21 => 0, 22 => 1, 24 => 1, 25 => 2, 111 => 2, 112 => 2, 121 => 0];
        $mod = [0 => 1, 1 => 0, 2 => 1, 11 => 1, 21 => 0, 111 => 1, 121 => 0];
        $zeroOne = [0 => 0, 1 => 0, 2 => 1, 21 => 1];
        $none = [0 => 0, 1 => 0, 2 => 0, 100 => 0];

        $cases = [
            'pl' => [0 => 2, 1 => 0, 2 => 1, 4 => 1, 5 => 2, 11 => 2, 12 => 2, 14 => 2, 21 => 2, 22 => 1, 24 => 1, 25 => 2, 112 => 2, 115 => 2],
            'ar' => [0 => 0, 1 => 1, 2 => 2, 3 => 3, 10 => 3, 11 => 4, 99 => 4, 100 => 5, 102 => 5, 103 => 3, 110 => 3, 111 => 4],
            'lt' => [0 => 2, 1 => 0, 2 => 1, 9 => 1, 10 => 2, 11 => 2, 12 => 2, 19 => 2, 20 => 2, 21 => 0, 22 => 1, 29 => 1, 111 => 2, 112 => 2],
            'lv' => [0 => 0, 1 => 1, 2 => 2, 11 => 2, 21 => 1, 111 => 2],
            'sl' => [0 => 3, 1 => 0, 2 => 1, 3 => 2, 4 => 2, 5 => 3, 101 => 0, 102 => 1, 103 => 2, 104 => 2, 105 => 3],
            'ga' => [0 => 4, 1 => 0, 2 => 1, 3 => 2, 6 => 2, 7 => 3, 10 => 3, 11 => 4],
            'cy' => [0 => 0, 1 => 1, 2 => 2, 3 => 3, 4 => 5, 6 => 4, 7 => 5],
            'gd' => [0 => 3, 1 => 0, 11 => 0, 2 => 1, 12 => 1, 3 => 2, 10 => 2, 13 => 2, 19 => 2, 20 => 3],
            'mt' => [0 => 1, 1 => 0, 2 => 1, 10 => 1, 11 => 2, 19 => 2, 20 => 3, 101 => 3, 103 => 1, 111 => 2],
            'fil' => [0 => 0, 1 => 0, 3 => 0, 4 => 1, 5 => 0, 6 => 1, 9 => 1, 10 => 0, 14 => 1, 24 => 1],
            'tl' => [1 => 0, 4 => 1],
            'br' => [0 => 4, 1 => 0, 2 => 1, 3 => 2, 4 => 2, 5 => 4, 9 => 2, 11 => 4, 12 => 4, 13 => 4, 19 => 4, 21 => 0, 22 => 1, 23 => 2, 71 => 4, 72 => 4, 73 => 4, 79 => 4, 91 => 4, 92 => 4, 93 => 4, 99 => 4, 171 => 4, 1000000 => 3],
        ];

        foreach (['vi', 'zh', 'ja', 'ko', 'th', 'id', 'ms', 'lo', 'km', 'my', 'bo', 'dz'] as $locale) {
            $cases[$locale] = $none;
        }
        foreach (['en', 'de', 'es', 'it', 'nl', 'sv', 'tr', 'xx', 'pt_PT', 'pt-pt'] as $locale) {
            $cases[$locale] = $two;
        }
        foreach (['ru', 'uk', 'be', 'hr', 'sr', 'bs'] as $locale) {
            $cases[$locale] = $slavic;
        }
        foreach (['cs', 'sk'] as $locale) {
            $cases[$locale] = [0 => 2, 1 => 0, 2 => 1, 4 => 1, 5 => 2, 22 => 2];
        }
        foreach (['ro', 'mo'] as $locale) {
            $cases[$locale] = [0 => 1, 1 => 0, 2 => 1, 19 => 1, 20 => 2, 100 => 2, 101 => 1, 119 => 1, 120 => 2];
        }
        foreach (['is', 'mk'] as $locale) {
            $cases[$locale] = $mod;
        }
        foreach (['fr', 'hi', 'fa', 'ff', 'kab', 'gu', 'kn', 'pt', 'pt_BR', 'hy', 'bn', 'as', 'zu', 'pa', 'mg', 'si'] as $locale) {
            $cases[$locale] = $zeroOne;
        }

        return array_map(
            static fn (string $locale, array $forms): array => [$locale, $forms],
            array_combine(array_keys($cases), array_keys($cases)),
            $cases
        );
    }

    #[DataProvider('pluralForms')]
    public function test_plural_forms(string $locale, array $forms): void
    {
        $actual = [];

        foreach (array_keys($forms) as $count) {
            $actual[$count] = (int) $this->choose('0|1|2|3|4|5|6|7', $count, $locale);
        }

        $this->assertSame($forms, $actual);
    }

    /** CLDR puts 0 in the singular form for these languages. */
    public function test_zero_is_singular_in_languages_where_cldr_says_so(): void
    {
        $wrong = [];

        foreach (['pt', 'zu', 'mg', 'bn', 'pa', 'si', 'as', 'hy'] as $locale) {
            if ($this->choose('one|other', 0, $locale) !== 'one') {
                $wrong[] = $locale;
            }
        }

        $this->assertSame([], $wrong);
    }

    /** CLDR: 1, 2, 3 and every number that does NOT end in 4, 6 or 9 is "one". */
    public function test_filipino_plural_rule(): void
    {
        $expected = [0 => 'one', 1 => 'one', 3 => 'one', 4 => 'other', 5 => 'one', 6 => 'other', 9 => 'other', 10 => 'one', 14 => 'other', 24 => 'other'];
        $actual = [];

        foreach (array_keys($expected) as $count) {
            $actual[$count] = $this->choose('one|other', $count, 'fil');
        }

        $this->assertSame($expected, $actual);
    }

    public function test_the_range_marker_never_reaches_the_text(): void
    {
        $this->assertSame('many', $this->choose('{0} none|[2,*] many', 1));
        $this->assertStringNotContainsString('[', $this->choose('{0} none|{1} one|[2,*] many', -1));
        $this->assertStringNotContainsString('[', $this->choose('[1,2] few|[3,4] more', 9));
    }

    public function test_spaces_inside_a_range(): void
    {
        $this->assertSame('some', $this->choose('{0} none|[1, *] some', 3));
    }

    public function test_segments_spanning_several_lines(): void
    {
        $this->assertSame("line 1\nline 2", $this->choose("{0} none|[1,*] line 1\nline 2", 3));
        $this->assertSame("line 1\nline 2", $this->choose("{0} line 1\nline 2|[1,*] some", 0));
    }

    public function test_a_fraction_does_not_match_an_exact_segment(): void
    {
        $this->assertNotSame('None', $this->choose('{0} None|some|many', 0.5));
        $this->assertNotSame('One', $this->choose('{1} One|some|many', 1.5));
    }

    public function test_a_fraction_is_plural_in_english(): void
    {
        $this->assertSame('apples', $this->choose('apple|apples', 1.5));
    }

    /** Two-form languages against the CLDR rules shipped with ICU. */
    public function test_two_form_languages_match_icu(): void
    {
        $locales = ['en', 'de', 'it', 'pt', 'pt_PT', 'pt_BR', 'fr', 'ff', 'kab', 'hy', 'hi', 'gu', 'kn', 'fa', 'bn', 'as', 'zu', 'pa', 'mg', 'si', 'fil'];
        $counts = [...range(0, 130), 0.5, 1.5, 2.5, 21.5];
        $wrong = [];

        foreach ($locales as $locale) {
            $icu = new \MessageFormatter($locale, '{0, plural, one{one} other{other}}');

            foreach ($counts as $count) {
                if ($this->choose('one|other', $count, $locale) !== $icu->format([$count])) {
                    $wrong[] = "$locale $count";
                }
            }
        }

        $this->assertSame([], $wrong);
    }

    public function test_fractions_where_icu_has_a_form_of_its_own(): void
    {
        $forms = ['vi' => 0, 'fil' => 0, 'ru' => 1, 'pl' => 1, 'cs' => 1, 'ro' => 1, 'sl' => 2, 'lv' => 2, 'lt' => 2, 'ar' => 5, 'cy' => 5, 'ga' => 4, 'br' => 4, 'gd' => 3, 'mt' => 3];

        foreach ($forms as $locale => $form) {
            foreach ([1.5, -1.5, 5.5] as $count) {
                $this->assertSame((string) $form, $this->choose('0|1|2|3|4|5|6', $count, $locale), "$locale $count");
            }
        }

        $this->assertSame('one', $this->choose('one|other', 1.0));
    }

    public function test_counts_outside_every_range(): void
    {
        $message = '{0} None|{1} One|[2,*] :count things';

        foreach (['vi', 'en'] as $locale) {
            foreach ([-1, 0.5, 1.5, -2.5] as $count) {
                $this->assertSame(':count things', $this->choose($message, $count, $locale));
            }
        }
    }

    public function test_negative_and_open_ranges(): void
    {
        $message = '{-1} minus one|[*,-2] less|{0} zero|[1,*] more';

        foreach ([-9 => 'less', -2 => 'less', -1 => 'minus one', 0 => 'zero', 1 => 'more'] as $count => $text) {
            $this->assertSame($text, $this->choose($message, $count));
        }

        $this->assertSame('more', $this->choose($message, 1e30));
    }

    public function test_segments_starting_with_a_placeholder_are_simple(): void
    {
        $message = '{0} none|{count} apple|{count} apples';

        $this->assertSame('{count} apple', $this->choose($message, 1));
        $this->assertSame('{count} apples', $this->choose($message, 4));
        $this->assertSame('[new] apples', $this->choose('[new] apple|[new] apples', 4));
    }
}
