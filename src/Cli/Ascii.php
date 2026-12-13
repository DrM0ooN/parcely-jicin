<?php

declare(strict_types=1);

namespace ParcelMap\Cli;

/**
 * Makes text safe to print on a console that is not UTF-8.
 *
 * The Windows console uses a legacy code page by default and shows UTF-8
 * Czech letters as garbage. Names of cadastral units are therefore printed
 * without diacritics ("Jicin"). A fixed table is enough for Czech and needs
 * no extension (iconv, intl and mbstring are all optional in PHP).
 */
final class Ascii
{
    private const WITHOUT_DIACRITICS = [
        'á' => 'a', 'č' => 'c', 'ď' => 'd', 'é' => 'e', 'ě' => 'e', 'í' => 'i', 'ň' => 'n', 'ó' => 'o',
        'ř' => 'r', 'š' => 's', 'ť' => 't', 'ú' => 'u', 'ů' => 'u', 'ý' => 'y', 'ž' => 'z',
        'Á' => 'A', 'Č' => 'C', 'Ď' => 'D', 'É' => 'E', 'Ě' => 'E', 'Í' => 'I', 'Ň' => 'N', 'Ó' => 'O',
        'Ř' => 'R', 'Š' => 'S', 'Ť' => 'T', 'Ú' => 'U', 'Ů' => 'U', 'Ý' => 'Y', 'Ž' => 'Z',
    ];

    public static function fold(string $text): string
    {
        $text = strtr($text, self::WITHOUT_DIACRITICS);

        // Whatever is still not printable ASCII becomes "?". The first pattern treats the text as UTF-8,
        // so one foreign letter gives one "?"; if the text is not valid UTF-8, fall back to single bytes.
        return preg_replace('/[^\x20-\x7E]/u', '?', $text)
            ?? (string) preg_replace('/[^\x20-\x7E]/', '?', $text);
    }
}
