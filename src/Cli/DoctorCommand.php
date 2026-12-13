<?php

declare(strict_types=1);

namespace ParcelMap\Cli;

use ParcelMap\Config;
use ParcelMap\Environment\PhpIniEditor;
use PDO;
use PDOException;

/**
 * `bin/console doctor` — verifies that this PHP installation can run the app.
 *
 * The application needs nothing but PHP, yet it does rely on a few bundled
 * extensions that a fresh Windows install leaves switched off. This command
 * says exactly what is missing, and with `--fix-ini` enables it on Windows.
 *
 * Output is kept ASCII-only on purpose: the Windows console does not use
 * UTF-8 by default and would garble Czech characters.
 */
final class DoctorCommand implements Command
{
    private const MIN_PHP_VERSION = '8.2.0';

    /** Extension name => what the application uses it for. */
    private const REQUIRED_EXTENSIONS = [
        'pdo_sqlite' => 'parcel database (SQLite)',
        'xmlreader' => 'streaming parser for the CUZK GML files',
        'zip' => 'unpacking downloaded datasets',
        'zlib' => 'gzip compression of map tiles',
        'openssl' => 'HTTPS downloads from CUZK',
    ];

    /**
     * Extensions the application itself never uses. Missing ones are a
     * warning, not a failure: the app runs, only the named tool does not.
     */
    private const OPTIONAL_EXTENSIONS = [
        'mbstring' => 'only needed to run the tests (PHPUnit)',
    ];

    public function __construct(
        private readonly Config $config,
        private readonly PhpIniEditor $iniEditor,
    ) {
    }

    public function name(): string
    {
        return 'doctor';
    }

    public function description(): string
    {
        return 'Check the PHP setup (add --fix-ini on Windows to enable missing extensions)';
    }

    public function run(array $args, Output $output): int
    {
        if (in_array('--fix-ini', $args, true)) {
            return $this->fixIni($output);
        }

        $output->line(sprintf('PHP %s on %s', PHP_VERSION, PHP_OS_FAMILY));
        $output->line('  binary:  ' . PHP_BINARY);
        $output->line('  php.ini: ' . (php_ini_loaded_file() ?: '(none loaded)'));
        $output->line();

        $problems = 0;

        if (version_compare(PHP_VERSION, self::MIN_PHP_VERSION, '>=')) {
            $output->ok('PHP version >= ' . self::MIN_PHP_VERSION);
        } else {
            $output->fail(sprintf('PHP %s or newer is required', self::MIN_PHP_VERSION));
            $problems++;
        }

        $missing = $this->missingExtensions(self::REQUIRED_EXTENSIONS);
        $missingOptional = $this->missingExtensions(self::OPTIONAL_EXTENSIONS);

        foreach (self::REQUIRED_EXTENSIONS as $extension => $purpose) {
            if (in_array($extension, $missing, true)) {
                $output->fail(sprintf('extension %s is not loaded - needed for: %s', $extension, $purpose));
                $problems++;
            } else {
                $output->ok(sprintf('extension %s', $extension));
            }
        }

        foreach (self::OPTIONAL_EXTENSIONS as $extension => $purpose) {
            if (in_array($extension, $missingOptional, true)) {
                $output->warn(sprintf('extension %s is not loaded - %s', $extension, $purpose));
            } else {
                $output->ok(sprintf('extension %s (optional)', $extension));
            }
        }

        if (!in_array('pdo_sqlite', $missing, true)) {
            if ($this->sqliteHasRtree()) {
                $output->ok('SQLite R*Tree module (spatial index)');
            } else {
                $output->fail('SQLite was built without the R*Tree module (spatial index)');
                $problems++;
            }
        }

        if ($this->ensureWritable($this->config->varDir)) {
            $output->ok('data directory is writable: ' . $this->config->varDir);
        } else {
            $output->fail('data directory is not writable: ' . $this->config->varDir);
            $problems++;
        }

        $output->line();

        if ($missing !== [] || $missingOptional !== []) {
            $this->printExtensionHint([...$missing, ...$missingOptional], $output);
            $output->line();
        }

        $output->line($problems === 0
            ? 'All good - the application can run here.'
            : sprintf('%d problem(s) found.', $problems));

        return $problems === 0 ? 0 : 1;
    }

    /**
     * @param array<string, string> $extensions extension name => purpose
     *
     * @return list<string> names of those that are not loaded
     */
    private function missingExtensions(array $extensions): array
    {
        return array_values(array_filter(
            array_keys($extensions),
            static fn (string $extension): bool => !extension_loaded($extension),
        ));
    }

    private function sqliteHasRtree(): bool
    {
        try {
            $pdo = new PDO('sqlite::memory:');
            $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
            $pdo->exec('CREATE VIRTUAL TABLE probe USING rtree(id, min_x, max_x, min_y, max_y)');

            return true;
        } catch (PDOException) {
            return false;
        }
    }

    private function ensureWritable(string $dir): bool
    {
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            return false;
        }

        return is_writable($dir);
    }

    /**
     * @param list<string> $missing
     */
    private function printExtensionHint(array $missing, Output $output): void
    {
        $output->line('How to enable the missing extensions:');

        switch (PHP_OS_FAMILY) {
            case 'Windows':
                $output->line('  php bin/console doctor --fix-ini');
                $output->line('  (creates or updates php.ini and enables: ' . implode(', ', $missing) . ')');
                break;
            case 'Linux':
                $output->line('  Debian/Ubuntu: sudo apt install php-sqlite3 php-zip php-xml php-mbstring');
                break;
            default:
                $output->line('  Enable them in the php.ini reported by: php --ini');
        }
    }

    /**
     * Windows only: enable the missing extensions in php.ini.
     *
     * A fresh Windows install has no php.ini at all, only the template
     * php.ini-development next to php.exe. In that case the template is copied
     * to php.ini with the needed lines uncommented. An existing php.ini is
     * edited in place after a timestamped backup.
     */
    private function fixIni(Output $output): int
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            $output->line('--fix-ini only supports the Windows build of PHP.');
            $output->line('On other systems install the extensions with the package manager (see: doctor).');

            return 1;
        }

        // The optional ones are enabled as well: whoever fixes the php.ini
        // this way should not have to edit it by hand later to run the tests.
        $missing = $this->missingExtensions(self::REQUIRED_EXTENSIONS + self::OPTIONAL_EXTENSIONS);

        if ($missing === []) {
            $output->line('Nothing to fix - all extensions are loaded.');

            return 0;
        }

        $loadedIni = php_ini_loaded_file();
        $phpDir = $this->findPhpDir($loadedIni === false ? 'php.ini-development' : 'ext');

        if ($loadedIni !== false) {
            $source = $loadedIni;
            $target = $loadedIni;
        } elseif ($phpDir !== null) {
            $source = $phpDir . DIRECTORY_SEPARATOR . 'php.ini-development';
            $target = $phpDir . DIRECTORY_SEPARATOR . 'php.ini';
        } else {
            $output->line('Could not find php.ini-development next to ' . PHP_BINARY . '.');
            $output->line('Create php.ini manually in the PHP folder and add these lines:');
            foreach ($missing as $extension) {
                $output->line('  extension=' . $extension);
            }

            return 1;
        }

        $extensionDir = $phpDir !== null && is_dir($phpDir . DIRECTORY_SEPARATOR . 'ext')
            ? $phpDir . DIRECTORY_SEPARATOR . 'ext'
            : null;

        return $this->writeIni($source, $target, $missing, $extensionDir, $output);
    }

    /**
     * Reads $source, enables the extensions and writes the result to $target.
     *
     * @param list<string> $extensions
     */
    private function writeIni(string $source, string $target, array $extensions, ?string $extensionDir, Output $output): int
    {
        $contents = @file_get_contents($source);

        if ($contents === false) {
            $output->line('Cannot read ' . $source);

            return 1;
        }

        $edit = $this->iniEditor->enable($contents, $extensions, $extensionDir);

        if (is_file($target)) {
            $backup = $target . '.bak-' . date('Ymd-His');

            if (!@copy($target, $backup)) {
                $output->line('Cannot create a backup of ' . $target . ' - nothing was changed.');

                return 1;
            }

            $output->line('Backup: ' . $backup);
        }

        if (@file_put_contents($target, $edit->contents) === false) {
            $output->line('Cannot write ' . $target . ' (try a terminal started as administrator).');

            return 1;
        }

        $output->line('Written: ' . $target);

        foreach ($edit->changes as $change) {
            $output->line('  + ' . $change);
        }

        $output->line();
        $output->line('Now run again: php bin/console doctor');
        $output->line('If it still reports "(none loaded)", point PHP at the file:');
        $output->line('  setx PHPRC "' . dirname($target) . '"   (then open a new terminal)');

        return 0;
    }

    /**
     * Finds the PHP installation directory, identified by an entry it must contain.
     *
     * PHP_BINARY can be a shim or a symlink (winget installs one), so the
     * resolved path is tried as well.
     */
    private function findPhpDir(string $mustContain): ?string
    {
        $candidates = [dirname(PHP_BINARY)];
        $resolved = realpath(PHP_BINARY);

        if ($resolved !== false) {
            $candidates[] = dirname($resolved);
        }

        foreach (array_unique($candidates) as $dir) {
            if (file_exists($dir . DIRECTORY_SEPARATOR . $mustContain)) {
                return $dir;
            }
        }

        return null;
    }
}
