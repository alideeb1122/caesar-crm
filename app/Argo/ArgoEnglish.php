<?php

namespace App\Argo;

/**
 * Text that may leave the CRM for Argo's developers: written in Latin letters, with none of another script. It cannot judge
 * the language itself; the reviewing head reads the copy before sending it.
 */
final class ArgoEnglish
{
    public static function is(string $text): bool
    {
        return preg_match('/\p{Latin}/u', $text) === 1 && ! self::foreign($text);
    }

    /** An upload's own name when it carries no other script, otherwise a neutral one with the same extension. */
    public static function fileName(string $name, int $position): string
    {
        return self::foreign($name) ? 'attachment-'.$position.'.'.strtolower(pathinfo($name, PATHINFO_EXTENSION)) : $name;
    }

    private static function foreign(string $text): bool
    {
        // The Arabic blocks also cover its digits and punctuation, which are not letters.
        return preg_match('/[^\P{L}\p{Latin}]|[\x{0600}-\x{06FF}\x{0750}-\x{077F}\x{08A0}-\x{08FF}\x{FB50}-\x{FDFF}\x{FE70}-\x{FEFC}]/u', $text) !== 0;
    }
}
