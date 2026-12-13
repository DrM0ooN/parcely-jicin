<?php

declare(strict_types=1);

namespace ParcelMap\Storage;

use ParcelMap\Domain\CadastralUnit;
use ParcelMap\Domain\CadastralUnitOutline;
use ParcelMap\Domain\Parcel;
use UnexpectedValueException;

/**
 * Parcels in the database: written one cadastral unit at a time by the
 * import, read by the API and by the tile builder.
 *
 * The read methods return database rows as they are (column names as keys).
 * Turning them into the JSON the frontend sees is the job of the API.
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
     * One parcel with everything the detail panel shows, or null when the id is unknown.
     *
     * The bounding box comes from the spatial index. Its numbers are rounded
     * outwards by a fraction of a metre, which is fine for its purpose:
     * telling the map which area to show.
     *
     * @return array<string, mixed>|null the parcel columns plus cadastral_unit_name, municipality_name
     *                                   and min_lon, min_lat, max_lon, max_lat
     */
    public function findParcel(int $id): ?array
    {
        $statement = $this->database->pdo()->prepare(
            'SELECT p.*, u.name AS cadastral_unit_name, m.name AS municipality_name,
                    b.min_lon, b.min_lat, b.max_lon, b.max_lat
               FROM parcel p
               JOIN cadastral_unit u ON u.code = p.cadastral_unit_code
               JOIN municipality m ON m.code = p.municipality_code
               JOIN parcel_bbox b ON b.id = p.id
              WHERE p.id = ?',
        );
        $statement->execute([$id]);
        $row = $statement->fetch();

        return $row === false ? null : $row;
    }

    /**
     * Parcels of one cadastral unit whose number starts with $labelPrefix.
     *
     * Parcel numbers repeat across cadastral units, so a number alone does
     * not identify a parcel; the unit is always part of the question.
     * Shorter numbers come first: typing "12" lists "12" before "120" and "12/3".
     *
     * @return list<array<string, mixed>> id, label, cadastral_unit_code, cadastral_unit_name, ref_lon, ref_lat
     *                                    and min_lon, min_lat, max_lon, max_lat
     */
    public function searchParcels(int $cadastralUnitCode, string $labelPrefix, int $limit): array
    {
        // The user's text is data, not a pattern: % and _ in it must match themselves.
        $pattern = addcslashes($labelPrefix, '\\%_') . '%';

        $statement = $this->database->pdo()->prepare(
            "SELECT p.id, p.label, p.cadastral_unit_code, u.name AS cadastral_unit_name, p.ref_lon, p.ref_lat,
                    b.min_lon, b.min_lat, b.max_lon, b.max_lat
               FROM parcel p
               JOIN cadastral_unit u ON u.code = p.cadastral_unit_code
               JOIN parcel_bbox b ON b.id = p.id
              WHERE p.cadastral_unit_code = ? AND p.label LIKE ? ESCAPE '\\'
              ORDER BY length(p.label), p.label
              LIMIT ?",
        );
        $statement->execute([$cadastralUnitCode, $pattern, $limit]);

        return $statement->fetchAll();
    }

    /**
     * The imported cadastral units.
     *
     * SQLite compares text byte by byte, so names starting with an accented
     * letter ("Češov") sort after "Z". Whoever shows the list to a person
     * should sort it again by Czech rules.
     *
     * The outline is left out on purpose: it is long, and reading it made this query the slow
     * part of GET /api/units. What the map needs from it, the place for the name, is stored
     * with the statistics of the unit.
     *
     * @return list<array<string, mixed>> code, name, parcel_count, min_lon, min_lat, max_lon, max_lat, and from
     *                                    the statistics label_lon, label_lat and arable_median_m2 - all three
     *                                    null when the statistics of the unit were never computed
     */
    public function units(): array
    {
        return $this->database->pdo()
            ->query(
                'SELECT u.code, u.name, u.parcel_count, u.min_lon, u.min_lat, u.max_lon, u.max_lat,
                        s.label_lon, s.label_lat, s.arable_median_m2
                   FROM cadastral_unit u
                   LEFT JOIN unit_statistics s ON s.unit_code = u.code
                  ORDER BY u.name',
            )
            ->fetchAll();
    }

    /**
     * Parcels and area per land type for every cadastral unit, as UnitStatistics stored them.
     *
     * @return array<int, array<string, array{parcelCount: int, areaM2: int}>> unit code => land type => totals;
     *                                                                         a unit without statistics is absent
     */
    public function landTypesByUnit(): array
    {
        $rows = $this->database->pdo()->query(
            'SELECT unit_code, land_type, parcel_count, area_m2 FROM unit_land_type ORDER BY unit_code, land_type',
        );

        $byUnit = [];

        foreach ($rows as $row) {
            $byUnit[$row['unit_code']][$row['land_type']] = [
                'parcelCount' => $row['parcel_count'],
                'areaM2' => $row['area_m2'],
            ];
        }

        return $byUnit;
    }

    /**
     * Totals over everything that is imported.
     *
     * @return array{unitCount: int, parcelCount: int, extent: array{float, float, float, float}|null,
     *               lastImportedAt: string|null} extent is [minLon, minLat, maxLon, maxLat], null without parcels
     */
    public function summary(): array
    {
        $row = $this->database->pdo()->query(
            'SELECT COUNT(*) AS unit_count, COALESCE(SUM(parcel_count), 0) AS parcel_count,
                    MIN(min_lon) AS min_lon, MIN(min_lat) AS min_lat, MAX(max_lon) AS max_lon, MAX(max_lat) AS max_lat,
                    MAX(imported_at) AS last_imported_at
               FROM cadastral_unit',
        )->fetch();

        return [
            'unitCount' => (int) $row['unit_count'],
            'parcelCount' => (int) $row['parcel_count'],
            'extent' => $row['min_lon'] === null
                ? null
                : [$row['min_lon'], $row['min_lat'], $row['max_lon'], $row['max_lat']],
            'lastImportedAt' => $row['last_imported_at'],
        ];
    }

    /**
     * For each land type: how many parcels have at least $minAreaM2, and their area together.
     *
     * This feeds the counter of the map filter. The query is answered from the index on
     * (land_type, area_m2) alone; reading the parcel rows, with their geometry, took eight
     * times longer on the whole district. A parcel without a known area counts as area 0,
     * the same rule the map tiles use.
     *
     * @return array<string, array{parcelCount: int, areaM2: int}> keyed by land type ("" for parcels
     *                                                             without one); types with no parcel are absent
     */
    public function totalsByLandType(int $minAreaM2): array
    {
        // The cast is needed for the same reason as in parcelsInBox(): PDO sends the number as text.
        $statement = $this->database->pdo()->prepare(
            "SELECT COALESCE(land_type, '') AS land_type, COUNT(*) AS parcel_count, COALESCE(SUM(area_m2), 0) AS area_m2
               FROM parcel
              WHERE COALESCE(area_m2, 0) >= CAST(? AS INTEGER)
              GROUP BY land_type",
        );
        $statement->execute([$minAreaM2]);

        $totals = [];

        foreach ($statement as $row) {
            $totals[$row['land_type']] = [
                'parcelCount' => (int) $row['parcel_count'],
                'areaM2' => (int) $row['area_m2'],
            ];
        }

        return $totals;
    }

    /**
     * Parcels whose bounding box overlaps the given box and whose area is at least $minAreaM2.
     *
     * This is the query behind every map tile. The spatial index narrows the
     * search to the parcels near the box; because it rounds outwards, a few
     * of them may lie just outside, which the caller's clipping sorts out.
     * A parcel without a known area counts as area 0.
     *
     * The rows are handed over one at a time, so a tile with tens of
     * thousands of parcels never holds all their geometry in memory.
     *
     * @param array{float, float, float, float} $box [minLon, minLat, maxLon, maxLat]
     *
     * @return iterable<array{id: int, land_type: string|null, area_m2: int|null, geometry: string}>
     */
    public function parcelsInBox(array $box, int $minAreaM2): iterable
    {
        [$minLon, $minLat, $maxLon, $maxLat] = $box;

        // PDO hands numbers to SQLite as text. An ordinary column converts them back, but the columns
        // of the spatial index and the COALESCE() expression have no type to convert to, and SQLite
        // ranks any text above any number: without the casts every comparison here would be false.
        $statement = $this->database->pdo()->prepare(
            'SELECT p.id, p.land_type, p.area_m2, p.geometry
               FROM parcel_bbox b
               JOIN parcel p ON p.id = b.id
              WHERE b.max_lon >= CAST(? AS REAL) AND b.min_lon <= CAST(? AS REAL)
                AND b.max_lat >= CAST(? AS REAL) AND b.min_lat <= CAST(? AS REAL)
                AND COALESCE(p.area_m2, 0) >= CAST(? AS INTEGER)',
        );
        $statement->execute([$minLon, $maxLon, $minLat, $maxLat, $minAreaM2]);

        while (($row = $statement->fetch()) !== false) {
            yield $row;
        }
    }

    /**
     * Cadastral units whose extent overlaps the given box, with their outlines.
     *
     * @param array{float, float, float, float} $box [minLon, minLat, maxLon, maxLat]
     *
     * @return list<array{code: int, name: string, outline: string}> outline is a GeoJSON MultiPolygon
     */
    public function unitOutlinesInBox(array $box): array
    {
        [$minLon, $minLat, $maxLon, $maxLat] = $box;

        // No spatial index here: there are at most 240 units, a plain comparison is fast enough.
        $statement = $this->database->pdo()->prepare(
            'SELECT code, name, outline
               FROM cadastral_unit
              WHERE outline IS NOT NULL
                AND max_lon >= ? AND min_lon <= ? AND max_lat >= ? AND min_lat <= ?
              ORDER BY code',
        );
        $statement->execute([$minLon, $maxLon, $minLat, $maxLat]);

        return $statement->fetchAll();
    }

    /**
     * A short text that changes whenever the imported data changes; null when nothing is imported.
     *
     * It names the folder of the tile cache and travels in tile URLs, so
     * neither the server nor a browser ever shows a tile built from older data.
     *
     * Every import that changes something stamps a unit with the current
     * time, so the latest stamp is such a text: "2026-12-13T13:32:21Z"
     * becomes "20261213133221". An import that finds everything unchanged
     * leaves the stamps, and therefore the version, alone.
     */
    public function dataVersion(): ?string
    {
        $lastImportedAt = $this->database->pdo()->query('SELECT MAX(imported_at) FROM cadastral_unit')->fetchColumn();

        return is_string($lastImportedAt) ? preg_replace('/\D/', '', $lastImportedAt) : null;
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
