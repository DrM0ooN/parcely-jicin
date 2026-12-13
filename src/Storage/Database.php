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

        CREATE VIRTUAL TABLE IF NOT EXISTS parcel_bbox USING rtree (id, min_lon, max_lon, min_lat, max_lat);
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
     * @template T
     *
     * @param callable(): T $work
     *
     * @return T
     */
    public function transaction(callable $work): mixed
    {
        $pdo = $this->pdo();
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
     * Moves everything from the write-ahead log into the main database file.
     *
     * Without it a freshly imported database can sit mostly in the `-wal`
     * file next to it, and the size of the main file says little.
     */
    public function checkpoint(): void
    {
        $this->pdo()->query('PRAGMA wal_checkpoint(TRUNCATE)')->closeCursor();
    }

    /**
     * Size of the database as SQLite itself counts it: pages times page size.
     * After checkpoint() this equals the size of the database file.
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

        // WAL lets the web server read while an import is writing.
        // With WAL, synchronous=NORMAL is safe against corruption and much faster than FULL.
        // Foreign keys are off by default in SQLite and must be switched on per connection.
        $pdo->exec('PRAGMA journal_mode = WAL');
        $pdo->exec('PRAGMA synchronous = NORMAL');
        $pdo->exec('PRAGMA foreign_keys = ON');
        $pdo->exec(self::SCHEMA);

        return $pdo;
    }
}
