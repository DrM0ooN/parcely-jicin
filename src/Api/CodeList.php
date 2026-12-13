<?php

declare(strict_types=1);

namespace ParcelMap\Api;

use RuntimeException;

/**
 * A code list from resources/: the Czech names for the codes used in the data.
 *
 * The CUZK files describe a parcel with keys such as "ArableGround". The
 * files land-types.csv and land-uses.csv translate them to the terms of the
 * Czech cadastre ("Orná půda"). The first line of a file names its columns;
 * the column "code" is the key.
 *
 * The file is read on first use, so a request that needs no labels (a map
 * tile, for example) does not pay for it.
 */
final class CodeList
{
    /** @var array<string, array<string, string>>|null rows keyed by code; null until first used */
    private ?array $rows = null;

    public function __construct(private readonly string $csvPath)
    {
    }

    /**
     * The Czech label of a code. A code the list does not know is returned
     * as it is: an unexplained key is more useful to the user than nothing.
     */
    public function label(string $code): string
    {
        return $this->load()[$code]['label_cs'] ?? $code;
    }

    public function has(string $code): bool
    {
        return isset($this->load()[$code]);
    }

    /**
     * @return list<array<string, string>> every row as column name => value, in file order
     */
    public function rows(): array
    {
        return array_values($this->load());
    }

    /**
     * @return array<string, array<string, string>>
     */
    private function load(): array
    {
        if ($this->rows !== null) {
            return $this->rows;
        }

        $handle = @fopen($this->csvPath, 'rb');

        if ($handle === false) {
            throw new RuntimeException('Cannot read the code list: ' . $this->csvPath);
        }

        try {
            // An empty escape character makes fgetcsv follow the usual CSV rules
            // (quotes are doubled); PHP 8.4 deprecates relying on its old default.
            $columns = fgetcsv($handle, null, ',', '"', '');

            if (!is_array($columns) || !in_array('code', $columns, true) || !in_array('label_cs', $columns, true)) {
                throw new RuntimeException(sprintf(
                    'The code list %s must start with a header that names the columns "code" and "label_cs".',
                    $this->csvPath,
                ));
            }

            $rows = [];

            while (($values = fgetcsv($handle, null, ',', '"', '')) !== false) {
                if ($values === [null]) {
                    continue; // blank line
                }

                if (count($values) !== count($columns)) {
                    throw new RuntimeException(sprintf(
                        'Unexpected line in %s: "%s" (expected %d columns).',
                        $this->csvPath,
                        implode(',', $values),
                        count($columns),
                    ));
                }

                $row = array_combine($columns, $values);
                $rows[$row['code']] = $row;
            }

            return $this->rows = $rows;
        } finally {
            fclose($handle);
        }
    }
}
