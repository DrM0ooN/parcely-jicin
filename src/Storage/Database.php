<?php

declare(strict_types=1);

namespace ParcelMap\Storage;

use PDO;
use RuntimeException;

/**
 * The SQLite database with parcels: opens the connection and creates the schema.
 *
 * The connection is opened on first use, not in the constructor. Creating
 * this object therefore never creates the database file, so `bin/console
 * doctor` or a web request before the first import leave `var/` untouched.
 */
final class Database
{
    public const IN_MEMORY = ':memory:';

    /**
     * Geometry is stored as GeoJSON text: readable in any SQLite browser,
     * decoded by PHP's native json_decode, and returned by the API verbatim.
     *
     * parcel_bbox is an R*Tree spatial index over the bounding boxes of the
     * parcels. It stores 32-bit floats rounded outwards, so a box found there
     * means "may intersect"; it is a fast filter, not an exact test.
     */
    private const SCHEMA = <<<'SQL'
        CREATE TABLE IF NOT EXISTS municipality (
            code INTEGER PRIMARY KEY,
            name TEXT NOT NULL
        );

        CREATE TABLE IF NOT EXISTS cadastral_unit (
            code INTEGER PRIMARY KEY,
            name TEXT NOT NULL,
            parcel_count INTEGER NOT NULL,
            min_lon REAL, min_lat REAL, max_lon REAL, max_lat REAL,   -- extent of its parcels
            outline TEXT,                 -- GeoJSON MultiPolygon from CadastralZoning
            source_last_modified TEXT,    -- Last-Modified of the CUZK file
            imported_at TEXT NOT NULL
        );

        CREATE TABLE IF NOT EXISTS parcel (
            id INTEGER PRIMARY KEY,                       -- cadastre parcel id
            cadastral_unit_code INTEGER NOT NULL REFERENCES cadastral_unit(code),
            municipality_code INTEGER NOT NULL REFERENCES municipality(code),
            label TEXT NOT NULL,
            area_m2 INTEGER,
            land_type TEXT,
            land_use TEXT,
            building_id INTEGER,
            changed_at TEXT,
            ref_lon REAL, ref_lat REAL,
            geometry TEXT NOT NULL                        -- GeoJSON Polygon, [lon, lat]
        );

        CREATE INDEX IF NOT EXISTS parcel_by_unit_and_label ON parcel (cadastral_unit_code, label);
        -- Lets the filter counter add up parcels from the index alone, without touching the geometry.
        CREATE INDEX IF NOT EXISTS parcel_by_land_type_and_area ON parcel (land_type, area_m2);

        CREATE VIRTUAL TABLE IF NOT EXISTS parcel_bbox USING rtree (id, min_lon, max_lon, min_lat, max_lat);

        -- Figures per cadastral unit, computed from its parcels after an import (see UnitStatistics).
        -- They have tables of their own on purpose: a column added to cadastral_unit would sit
        -- behind the long outline text, and SQLite has to step over that text to reach it.
        CREATE TABLE IF NOT EXISTS unit_statistics (
            unit_code INTEGER PRIMARY KEY REFERENCES cadastral_unit(code),
            label_lon REAL, label_lat REAL,    -- where the map writes the name of the unit
            arable_median_m2 INTEGER           -- median area of its arable parcels; NULL when it has none
        );

        CREATE TABLE IF NOT EXISTS unit_land_type (
            unit_code INTEGER NOT NULL REFERENCES cadastral_unit(code),
            land_type TEXT NOT NULL,           -- empty text for parcels without a land type
            parcel_count INTEGER NOT NULL,
            area_m2 INTEGER NOT NULL,
            PRIMARY KEY (unit_code, land_type)
        ) WITHOUT ROWID;
        SQL;

    private ?PDO $pdo = null;

    /**
     * @param string $path database file, or Database::IN_MEMORY for a private throw-away database (tests)
     */
    public function __construct(private readonly string $path)
    {
    }

    public function pdo(): PDO
    {
        return $this->pdo ??= $this->connect();
    }

    /**
     * Runs $work inside one transaction: either everything it wrote is kept,
     * or - when it throws - nothing is.
     *
     * Called while a transaction is already open, it simply runs $work as a part of that one.
     * Two steps that each protect themselves can so be joined into one all-or-nothing step by
     * whoever calls them both; the outermost call decides when the work is kept.
     *
     * @template T
     *
     * @param callable(): T $work
     *
     * @return T
     */
    public function transaction(callable $work): mixed
    {
        $pdo = $this->pdo();

        if ($pdo->inTransaction()) {
            return $work();
        }

        $pdo->beginTransaction();

        try {
            $result = $work();
            $pdo->commit();

            return $result;
        } finally {
            // Still open here means $work or the commit threw.
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
        }
    }

    /**
     * Size of the database as SQLite itself counts it: pages times page size.
     * Outside a transaction this equals the size of the database file.
     */
    public function sizeInBytes(): int
    {
        $pdo = $this->pdo();

        return (int) $pdo->query('PRAGMA page_count')->fetchColumn()
            * (int) $pdo->query('PRAGMA page_size')->fetchColumn();
    }

    private function connect(): PDO
    {
        if ($this->path !== self::IN_MEMORY) {
            $dir = dirname($this->path);

            if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
                throw new RuntimeException('Cannot create the data directory: ' . $dir);
            }
        }

        $pdo = new PDO('sqlite:' . $this->path, options: [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);

        // The classic rollback journal, on purpose not WAL. PHP opens a new connection for every
        // web request, and in WAL mode closing the last connection tidies up the -wal and -shm
        // files: measured on Windows at 11 ms or more per request, against 0.06 ms here.
        // The price: a web request that arrives while an import is committing waits for it.
        // The mode is stored in the file, so setting it also converts a database created as WAL.
        $pdo->exec('PRAGMA journal_mode = DELETE');
        // Foreign keys are off by default in SQLite and must be switched on per connection.
        $pdo->exec('PRAGMA foreign_keys = ON');
        $pdo->exec(self::SCHEMA);

        return $pdo;
    }
}
