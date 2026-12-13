<?php

declare(strict_types=1);

namespace ParcelMap\Environment;

/**
 * Enables extensions in the text of a php.ini file.
 *
 * Why this exists: the official Windows build of PHP ships without a php.ini,
 * so extensions such as pdo_sqlite or openssl are present on disk but not
 * loaded. The stock `php.ini-development` lists them commented out
 * (`;extension=pdo_sqlite`); this class uncomments what the application needs.
 *
 * It only transforms text and touches no files, which keeps it easy to test.
 */
final class PhpIniEditor
{
    /**
     * @param list<string> $extensions   extension names, e.g. ['pdo_sqlite', 'zip']
     * @param string|null  $extensionDir absolute path of PHP's `ext` directory; set only
     *                                   when the file has no active extension_dir yet
     */
    public function enable(string $ini, array $extensions, ?string $extensionDir = null): PhpIniEdit
    {
        $eol = str_contains($ini, "\r\n") ? "\r\n" : "\n";
        $changes = [];

        if ($extensionDir !== null && !$this->hasActiveDirective($ini, 'extension_dir')) {
            $line = sprintf('extension_dir = "%s"', rtrim($extensionDir, '/\\'));
            $ini = $this->uncommentOrAppend($ini, '/^;[ \t]*extension_dir[ \t]*=[ \t]*"ext"[ \t]*(\r?)$/m', $line, $eol);
            $changes[] = $line;
        }

        foreach ($extensions as $extension) {
            $name = preg_quote($extension, '/');
            // Accept both the modern form (extension=zip) and the legacy one (extension=php_zip.dll).
            $value = '"?(?:php_)?' . $name . '(?:\.dll)?"?';

            if (preg_match('/^[ \t]*extension[ \t]*=[ \t]*' . $value . '[ \t]*\r?$/mi', $ini) === 1) {
                continue; // already enabled
            }

            $line = 'extension=' . $extension;
            $ini = $this->uncommentOrAppend($ini, '/^;[ \t]*extension[ \t]*=[ \t]*' . $value . '[ \t]*(\r?)$/mi', $line, $eol);
            $changes[] = $line;
        }

        return new PhpIniEdit($ini, $changes);
    }

    private function hasActiveDirective(string $ini, string $directive): bool
    {
        return preg_match('/^[ \t]*' . preg_quote($directive, '/') . '[ \t]*=/m', $ini) === 1;
    }

    /**
     * Replaces the first commented-out line matching $commentedPattern with $line.
     * If the file has no such line, $line is appended at the end instead.
     *
     * The pattern must capture the optional "\r" before the line end as group 1
     * so Windows line endings are preserved.
     */
    private function uncommentOrAppend(string $ini, string $commentedPattern, string $line, string $eol): string
    {
        $replaced = preg_replace_callback(
            $commentedPattern,
            static fn (array $match): string => $line . $match[1],
            $ini,
            1,
            $count,
        );

        if ($replaced !== null && $count === 1) {
            return $replaced;
        }

        return rtrim($ini, "\r\n") . $eol . $line . $eol;
    }
}
