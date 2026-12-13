<?php

declare(strict_types=1);

namespace ParcelMap\Storage;

use ParcelMap\Domain\CadastralUnit;
use ParcelMap\Domain\CadastralUnitOutline;
use ParcelMap\Domain\Parcel;
use UnexpectedValueException;

/**
 * Writes parcels to the database, one cadastral unit at a time.
 *
 * Read methods for the API and the tile builder are added in later steps.
 */
final class ParcelRepository
{
    public function __construct(private readonly Database $database)
    {
    }

    /**
     * Replaces everything stored for one cadastral unit with $features.
     *
     * It all happens in one transaction: readers see either the old state of
     * the unit or the new one, and if anything fails half-way (a broken file,
     * a full disk) the old data stays. Importing the same file twice gives
     * the same result, which is what makes the import safe to repeat.
     *
     * $features is consumed as a stream, so a unit never has to fit in memory.
     *
     * @param iterable<Parcel|CadastralUnitOutline> $features             what CpxReader yields for the unit's file
     * @param string|null                           $sourceLastModified   Last-Modified of the source file; remembered
     *                                                                    so the next import can tell if anything changed
     *
     * @return int number of parcels stored
     */
    public function replaceUnit(CadastralUnit $unit, iterable $features, ?string $sourceLastModified): int
    {
        return $this->database->transaction(function () use ($unit, $features, $sourceLastModified): int {
            $pdo = $this->database->pdo();
            $importedAt = gmdate('Y-m-d\TH:i:s\Z');

            // The R*Tree is a separate table with no foreign key, so its rows are removed by hand - and first,
            // while the parcel table can still say which ids belong to the unit.
            $pdo->prepare('DELETE FROM parcel_bbox WHERE id IN (SELECT id FROM parcel WHERE cadastral_unit_code = ?)')
                ->execute([$unit->code]);
            $pdo->prepare('DELETE FROM parcel WHERE cadastral_unit_code = ?')
                ->execute([$unit->code]);

            // Parcels reference the unit row, so it has to exist before the first parcel is inserted.
            // The count, extent and outline are only known after the whole file was read; they are filled in below.
            $pdo->prepare(
                'INSERT INTO cadastral_unit (code, name, parcel_count, imported_at) VALUES (?, ?, 0, ?)
                 ON CONFLICT (code) DO UPDATE SET name = excluded.name',
            )->execute([$unit->code, $unit->name, $importedAt]);

            $insertMunicipality = $pdo->prepare(
                'INSERT INTO municipality (code, name) VALUES (?, ?)
                 ON CONFLICT (code) DO UPDATE SET name = excluded.name',
            );
            $insertParcel = $pdo->prepare(
                'INSERT INTO parcel (id, cadastral_unit_code, municipality_code, label, area_m2, land_type, land_use,
                                     building_id, changed_at, ref_lon, ref_lat, geometry)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            );
            $insertBoundingBox = $pdo->prepare(
                'INSERT INTO parcel_bbox (id, min_lon, max_lon, min_lat, max_lat) VALUES (?, ?, ?, ?, ?)',
            );

            $parcelCount = 0;
            $knownMunicipalities = [];
            $extent = null;
            $outline = null;

            foreach ($features as $feature) {
                if ($feature instanceof CadastralUnitOutline) {
                    $this->assertSameUnit($unit, $feature->code, 'The outline');
                    $outline = $this->encodeGeometry($feature->geoJsonGeometry());

                    continue;
                }

                $this->assertSameUnit($unit, $feature->cadastralUnitCode, sprintf('Parcel %d', $feature->id));

                if (!isset($knownMunicipalities[$feature->municipalityCode])) {
                    $insertMunicipality->execute([$feature->municipalityCode, $feature->municipalityName]);
                    $knownMunicipalities[$feature->municipalityCode] = true;
                }

                [$minLon, $minLat, $maxLon, $maxLat] = $feature->boundingBox();

                $insertParcel->execute([
                    $feature->id,
                    $feature->cadastralUnitCode,
                    $feature->municipalityCode,
                    $feature->label,
                    $feature->areaM2,
                    $feature->landType,
                    $feature->landUse,
                    $feature->buildingId,
                    $feature->changedAt,
                    $feature->referencePoint[0] ?? null,
                    $feature->referencePoint[1] ?? null,
                    $this->encodeGeometry($feature->geoJsonGeometry()),
                ]);
                $insertBoundingBox->execute([$feature->id, $minLon, $maxLon, $minLat, $maxLat]);

                $extent = $extent === null
                    ? [$minLon, $minLat, $maxLon, $maxLat]
                    : [min($extent[0], $minLon), min($extent[1], $minLat), max($extent[2], $maxLon), max($extent[3], $maxLat)];
                $parcelCount++;
            }

            $pdo->prepare(
                'UPDATE cadastral_unit
                    SET parcel_count = ?, min_lon = ?, min_lat = ?, max_lon = ?, max_lat = ?,
                        outline = ?, source_last_modified = ?, imported_at = ?
                  WHERE code = ?',
            )->execute([
                $parcelCount,
                $extent[0] ?? null,
                $extent[1] ?? null,
                $extent[2] ?? null,
                $extent[3] ?? null,
                $outline,
                $sourceLastModified,
                $importedAt,
                $unit->code,
            ]);

            return $parcelCount;
        });
    }

    /**
     * What the database holds for a unit, as far as the importer needs to know.
     *
     * @return array{parcelCount: int, sourceLastModified: string|null}|null null when the unit was never imported
     */
    public function importedUnit(int $code): ?array
    {
        $statement = $this->database->pdo()->prepare(
            'SELECT parcel_count, source_last_modified FROM cadastral_unit WHERE code = ?',
        );
        $statement->execute([$code]);
        $row = $statement->fetch();

        if ($row === false) {
            return null;
        }

        return [
            'parcelCount' => (int) $row['parcel_count'],
            'sourceLastModified' => $row['source_last_modified'],
        ];
    }

    /**
     * Rows of a unit are deleted by its code before a re-import. A row stored
     * under another code would survive that and collide with itself next time,
     * so a file that mixes units is refused instead.
     */
    private function assertSameUnit(CadastralUnit $unit, int $actualCode, string $what): void
    {
        if ($actualCode !== $unit->code) {
            throw new UnexpectedValueException(sprintf(
                '%s belongs to cadastral unit %d, but unit %d (%s) is being imported.',
                $what,
                $actualCode,
                $unit->code,
                $unit->name,
            ));
        }
    }

    /**
     * @param array<string, mixed> $geometry
     */
    private function encodeGeometry(array $geometry): string
    {
        // PRESERVE_ZERO_FRACTION keeps a coordinate such as 15.0 a float ("15.0") when it is decoded again.
        return json_encode($geometry, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
    }
}
