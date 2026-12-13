<?php

declare(strict_types=1);

namespace ParcelMap\Import;

use InvalidArgumentException;
use ParcelMap\Domain\CadastralUnit;
use RuntimeException;

/**
 * The cadastral units of the Jicin district, read from resources/cadastral-units.csv.
 *
 * The CUZK publishes one data file per unit, addressed by the unit code, so
 * this list is what tells the importer which files exist. It also protects
 * the CUZK server from requests for mistyped codes.
 */
final class CadastralUnitCatalog
{
    /**
     * Imported when the user does not choose: the town of Jicin and three
     * units that share a border with it. The assignment asks for Jicin plus
     * at least three more units.
     */
    private const DEFAULT_SELECTION = [659541, 641243, 776530, 740225];

    /** @var array<int, CadastralUnit> keyed by unit code, in file order */
    private readonly array $units;

    public function __construct(string $csvPath)
    {
        $this->units = $this->load($csvPath);
    }

    /**
     * @return list<CadastralUnit>
     */
    public function all(): array
    {
        return array_values($this->units);
    }

    public function get(int $code): CadastralUnit
    {
        return $this->units[$code] ?? throw new InvalidArgumentException(sprintf(
            'Unknown cadastral unit code %d. The known codes are listed in resources/cadastral-units.csv.',
            $code,
        ));
    }

    /**
     * @return list<CadastralUnit>
     */
    public function defaultSelection(): array
    {
        return array_map($this->get(...), self::DEFAULT_SELECTION);
    }

    /**
     * @return array<int, CadastralUnit>
     */
    private function load(string $csvPath): array
    {
        $handle = @fopen($csvPath, 'rb');

        if ($handle === false) {
            throw new RuntimeException('Cannot read the list of cadastral units: ' . $csvPath);
        }

        try {
            // An empty escape character makes fgetcsv follow the usual CSV rules
            // (quotes are doubled); PHP 8.4 deprecates relying on its old default.
            fgetcsv($handle, null, ',', '"', ''); // header line: code,name

            $units = [];

            while (($row = fgetcsv($handle, null, ',', '"', '')) !== false) {
                if ($row === [null]) {
                    continue; // blank line
                }

                if (count($row) !== 2 || !ctype_digit($row[0]) || $row[1] === '') {
                    throw new RuntimeException(sprintf(
                        'Unexpected line in %s: "%s" (expected "code,name").',
                        $csvPath,
                        implode(',', $row),
                    ));
                }

                $units[(int) $row[0]] = new CadastralUnit((int) $row[0], $row[1]);
            }

            return $units;
        } finally {
            fclose($handle);
        }
    }
}
