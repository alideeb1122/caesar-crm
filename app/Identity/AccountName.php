<?php

namespace App\Identity;

/**
 * OWNER-INTERFACE-REFRESH: how a CRM user or team account name reads on screen. Arabic screens prefix the honorific
 * "أ. " (once, even when the stored name already carries it); English screens show the stored name as is. Presentation
 * only: stored names, form values, identifiers, search, exports, audit, APIs and mail never pass through here.
 */
final class AccountName
{
    public const ARABIC_HONORIFIC = 'أ. ';

    /** The locale's stored name, else the other language's; blank when neither is set, so callers keep their own fallback. */
    public static function display(?string $ar, ?string $en, string $locale): string
    {
        $ar = trim((string) $ar);
        $en = trim((string) $en);

        return self::honorific($locale === 'ar' ? ($ar !== '' ? $ar : $en) : ($en !== '' ? $en : $ar), $locale);
    }

    /** An already chosen account name with the Arabic honorific; blank stays blank. */
    public static function honorific(?string $name, string $locale): string
    {
        $name = trim((string) $name);
        if ($name === '' || $locale !== 'ar' || preg_match('/\Aأ\.\s*/u', $name) === 1) {
            return $name;
        }

        return self::ARABIC_HONORIFIC.$name;
    }
}
