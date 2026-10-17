<?php

namespace App\Visa;

use Normalizer;
use RuntimeException;

/**
 * Catalog name cleaning and the D-149 comparison key.
 *
 * Display: NFC, every space separator (incl. NBSP) collapsed to one ASCII space, trimmed.
 * Key: display -> NFKC -> lowercase -> NFKC -> drop standalone nonspacing marks (Arabic harakat,
 * shadda, sukun, dagger alef, Quranic marks, accents left without a precomposed letter) and tatweel -> collapse spaces.
 * Precomposed letters stay distinct: أ/إ/آ/ا, ة/ه, ى/ي, ی/ي, é/e and Arabic-Indic/ASCII digits are not merged.
 */
final class CatalogNames
{
    /** Controls (incl. tab/newline), format/bidi controls, line/paragraph separators, private/unassigned and invisible fillers. */
    private const UNSAFE = '/[\p{Cc}\p{Cf}\p{Co}\p{Cn}\p{Zl}\p{Zp}\x{034F}\x{115F}\x{1160}\x{3164}\x{FFA0}\x{FE00}-\x{FE0F}\x{E0100}-\x{E01EF}]/u';

    public function isSafe(string $value): bool
    {
        return mb_check_encoding($value, 'UTF-8') && preg_match(self::UNSAFE, $value) === 0;
    }

    public function display(string $value): string
    {
        return $this->spaces($this->normalize($value, Normalizer::FORM_C));
    }

    public function key(string $value): string
    {
        $folded = $this->normalize(mb_strtolower($this->normalize($this->display($value), Normalizer::FORM_KC), 'UTF-8'), Normalizer::FORM_KC);

        return $this->spaces(preg_replace('/[\p{Mn}\x{0640}]/u', '', $folded));
    }

    private function normalize(string $value, int $form): string
    {
        if (! $this->isSafe($value)) {
            throw new RuntimeException('Catalog names must be checked with isSafe() first.');
        }
        $normalized = Normalizer::normalize($value, $form);
        if ($normalized === false) {
            throw new RuntimeException('Unicode normalization failed.');
        }

        return $normalized;
    }

    private function spaces(string $value): string
    {
        return trim(preg_replace('/[\p{Zs}\s]+/u', ' ', $value), ' ');
    }
}
