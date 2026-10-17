<?php

namespace Tests\Unit;

use App\Visa\CatalogNames;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use RuntimeException;

#[RequiresPhpExtension('intl')]
class VisaCatalogNamesTest extends TestCase
{
    #[DataProvider('equivalents')]
    public function test_comparison_marks_spacing_case_and_compatibility_forms_share_a_key(string $first, string $second): void
    {
        $names = new CatalogNames;
        $this->assertSame($names->key($first), $names->key($second));
    }

    public static function equivalents(): array
    {
        return [
            'harakat and shadda' => ['مُحَمَّد', 'محمد'],
            'tanween and sukun' => ['كتابٌ مْ', 'كتاب م'],
            'dagger alef' => ["ه\u{0670}ذا", 'هذا'],
            'tatweel' => ['مـــصر', 'مصر'],
            'nbsp and repeated spaces' => ["  الولايات\u{00A0}\u{00A0}المتحدة  ", 'الولايات المتحدة'],
            'thin and ideographic spaces' => ["دبي\u{2009}\u{3000}مول", 'دبي مول'],
            'latin case' => ['VFS Global', 'vfs global'],
            'decomposed latin accent' => ["Cafe\u{0301}", 'Café'],
            'accent without a precomposed letter' => ["Q\u{0301}atar", 'qatar'],
            'arabic presentation forms' => ["\u{FEFB}", 'لا'],
            'fullwidth latin' => ['ＶＦＳ', 'vfs'],
            'decomposed hamza composes' => ["ا\u{0654}", 'أ'],
        ];
    }

    #[DataProvider('distinct')]
    public function test_meaningful_letters_are_not_conflated(string $first, string $second): void
    {
        $names = new CatalogNames;
        $this->assertNotSame($names->key($first), $names->key($second));
    }

    public static function distinct(): array
    {
        return [
            'ta marbuta and heh' => ['مدرسة', 'مدرسه'],
            'alef maqsura and ya' => ['مصطفى', 'مصطفي'],
            'hamza alef and bare alef' => ['أحمد', 'احمد'],
            'madda alef and bare alef' => ['آمنة', 'امنة'],
            'persian and arabic ya' => ['علی', 'علي'],
            'arabic-indic and ascii digits' => ['٣', '3'],
            'internal space kept' => ['أبو ظبي', 'أبوظبي'],
            'precomposed latin accent' => ['Café', 'Cafe'],
        ];
    }

    #[DataProvider('unsafe')]
    public function test_invisible_control_and_bidi_characters_are_rejected_not_stripped(string $value): void
    {
        $names = new CatalogNames;
        $this->assertFalse($names->isSafe($value));
        $this->expectException(RuntimeException::class);
        $names->key($value);
    }

    public static function unsafe(): array
    {
        return [
            'right-to-left override' => ["مصر\u{202E}"],
            'right-to-left isolate' => ["\u{2067}مصر"],
            'left-to-right mark' => ["مصر\u{200E}"],
            'arabic letter mark' => ["مصر\u{061C}"],
            'zero width space' => ["مص\u{200B}ر"],
            'zero width joiner' => ["مص\u{200D}ر"],
            'byte order mark' => ["\u{FEFF}مصر"],
            'soft hyphen' => ["مص\u{00AD}ر"],
            'tab' => ["مصر\tالعربية"],
            'newline' => ["مصر\n"],
            'nul' => ["مصر\0"],
            'line separator' => ["مصر\u{2028}"],
            'combining grapheme joiner' => ["مص\u{034F}ر"],
            'variation selector' => ["مصر\u{FE0F}"],
            'hangul filler' => ["\u{3164}"],
            'private use' => ["مصر\u{E000}"],
            'invalid utf-8' => ["مصر\xC3"],
        ];
    }

    public function test_display_keeps_letters_and_marks_but_normalizes_spacing_and_composition(): void
    {
        $names = new CatalogNames;
        $this->assertSame('مُحَمَّد علي', $names->display("  مُحَمَّد\u{00A0}\u{00A0} علي "));
        $this->assertSame('Café', $names->display("Cafe\u{0301}"));
        $this->assertSame("\u{FEFB}", $names->display("\u{FEFB}"));
        $this->assertSame('', $names->display("\u{00A0} "));
    }

    public function test_marks_or_tatweel_alone_produce_an_empty_key(): void
    {
        $names = new CatalogNames;
        $this->assertSame('', $names->key("\u{0640}\u{064E}\u{0651}"));
        $this->assertSame('', $names->key(" \u{00A0}"));
    }

    public function test_compatibility_expansion_is_visible_to_length_checks(): void
    {
        $this->assertGreaterThan(1, mb_strlen((new CatalogNames)->key("\u{FDFA}")));
    }
}
