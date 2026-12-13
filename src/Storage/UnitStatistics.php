<?php

declare(strict_types=1);

namespace ParcelMap\Storage;

use ParcelMap\Domain\LabelPoint;
use PDO;

/**
 * Figures about each cadastral unit that the map shows when zoomed out: how
 * much land of each type it has, how large its typical arable parcel is, and
 * where its name is written.
 *
 * They are computed from the parcels and the outline already in the database
 * and stored, so that the API only reads a few small rows. The import
 * refreshes them for every unit it writes; `bin/console stats:build` refreshes
 * them all, for a database imported before the statistics existed.
 */
final class UnitStatistics
{
    /** The land type (druh pozemku) "orna puda", as the CUZK data spell it. */
    public const ARABLE_LAND = 'ArableGround';

    public function __construct(private readonly Database $database)
    {
    }

    /**
     * Computes and stores the statistics of one unit, replacing what was stored for it.
     * A unit that is not in the database is left alone.
     */
    public function refresh(int $unitCode): void
    {
        $this->database->transaction(function () use ($unitCode): void {
            $pdo = $this->database->pdo();

            $find = $pdo->prepare('SELECT min_lon, min_lat, max_lon, max_lat, outline FROM cadastral_unit WHERE code = ?');
            $find->execute([$unitCode]);
            $unit = $find->fetch();

            if ($unit === false) {
                return;
            }

            // Area and number of parcels per land type: SQLite adds them up in one pass over the unit.
            $pdo->prepare('DELETE FROM unit_land_type WHERE unit_code = ?')->execute([$unitCode]);
            $pdo->prepare(
                "INSERT INTO unit_land_type (unit_code, land_type, parcel_count, area_m2)
                 SELECT cadastral_unit_code, COALESCE(land_type, ''), COUNT(*), COALESCE(SUM(area_m2), 0)
                   FROM parcel INDEXED BY parcel_by_unit_and_label
                  WHERE cadastral_unit_code = ?
                  GROUP BY land_type",
            )->execute([$unitCode]);

            // Both queries name the index that leads to the parcels of one unit. Left to itself,
            // SQLite answered the second one from the index on (land_type, area_m2), which is
            // sorted the right way but covers the arable parcels of the whole district: computing
            // all 240 units then took 67 s.
            $arableAreas = $pdo->prepare(
                'SELECT area_m2 FROM parcel INDEXED BY parcel_by_unit_and_label
                  WHERE cadastral_unit_code = ? AND land_type = ? AND area_m2 IS NOT NULL
                  ORDER BY area_m2',
            );
            $arableAreas->execute([$unitCode, self::ARABLE_LAND]);

            $labelPoint = $this->labelPoint($unit);

            $pdo->prepare(
                'INSERT INTO unit_statistics (unit_code, label_lon, label_lat, arable_median_m2) VALUES (?, ?, ?, ?)
                 ON CONFLICT (unit_code) DO UPDATE
                    SET label_lon = excluded.label_lon, label_lat = excluded.label_lat,
                        arable_median_m2 = excluded.arable_median_m2',
            )->execute([
                $unitCode,
                $labelPoint[0] ?? null,
                $labelPoint[1] ?? null,
                $this->median($arableAreas->fetchAll(PDO::FETCH_COLUMN)),
            ]);
        });
    }

    /**
     * Refreshes the statistics of every imported unit.
     *
     * @return int number of units
     */
    public function refreshAll(): int
    {
        $codes = $this->database->pdo()
            ->query('SELECT code FROM cadastral_unit ORDER BY code')
            ->fetchAll(PDO::FETCH_COLUMN);

        // One transaction around all of them: a single write to the disk instead of one per unit.
        $this->database->transaction(function () use ($codes): void {
            foreach ($codes as $code) {
                $this->refresh((int) $code);
            }
        });

        return count($codes);
    }

    /**
     * The middle value: half of the parcels are smaller, half are larger. With an even number
     * of parcels it is the average of the two in the middle, rounded to whole square metres.
     *
     * The median is used, not the average, because a few very large fields would pull an
     * average far above the size of the parcels one actually meets in the unit.
     *
     * @param list<int|string> $sortedAreas ascending
     */
    private function median(array $sortedAreas): ?int
    {
        $count = count($sortedAreas);

        if ($count === 0) {
            return null;
        }

        $upper = intdiv($count, 2);

        return $count % 2 === 1
            ? (int) $sortedAreas[$upper]
            : (int) round(((int) $sortedAreas[$upper - 1] + (int) $sortedAreas[$upper]) / 2);
    }

    /**
     * Where the map writes the name of the unit: inside its outline, or in the middle of its
     * parcels when the source file had no outline.
     *
     * @param array<string, mixed> $unit min_lon, min_lat, max_lon, max_lat and outline of a cadastral_unit row
     *
     * @return array{float, float}|null [lon, lat]; null for a unit with neither outline nor parcels
     */
    private function labelPoint(array $unit): ?array
    {
        if ($unit['outline'] !== null) {
            $outline = json_decode($unit['outline'], true, 512, JSON_THROW_ON_ERROR);
            $point = LabelPoint::of($outline['coordinates']);

            if ($point !== null) {
                return $point;
            }
        }

        if ($unit['min_lon'] === null) {
            return null;
        }

        return [
            round(($unit['min_lon'] + $unit['max_lon']) / 2, 7),
            round(($unit['min_lat'] + $unit['max_lat']) / 2, 7),
        ];
    }
}
