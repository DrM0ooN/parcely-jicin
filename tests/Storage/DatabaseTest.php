<?php

declare(strict_types=1);

namespace ParcelMap\Tests\Storage;

use ParcelMap\Storage\Database;
use PDO;
use PDOException;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class DatabaseTest extends TestCase
{
    public function testCreatesTheSchema(): void
    {
        $pdo = (new Database(Database::IN_MEMORY))->pdo();

        $tables = $pdo
            ->query("SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'parcel_bbox_%' ORDER BY name")
            ->fetchAll(PDO::FETCH_COLUMN);

        self::assertSame(
            ['cadastral_unit', 'municipality', 'parcel', 'parcel_bbox', 'unit_land_type', 'unit_statistics'],
            $tables,
        );
    }

    public function testForeignKeysAreEnforced(): void
    {
        $pdo = (new Database(Database::IN_MEMORY))->pdo();

        $this->expectException(PDOException::class);
        $this->expectExceptionMessage('FOREIGN KEY');

        // Neither cadastral unit 1 nor municipality 1 exists.
        $pdo->exec("INSERT INTO parcel (id, cadastral_unit_code, municipality_code, label, geometry) VALUES (1, 1, 1, '1', '{}')");
    }

    public function testSpatialIndexFindsABoxThatOverlapsTheQueryWindow(): void
    {
        $pdo = (new Database(Database::IN_MEMORY))->pdo();
        $pdo->exec('INSERT INTO parcel_bbox (id, min_lon, max_lon, min_lat, max_lat) VALUES (1, 15.0, 15.1, 50.0, 50.1)');
        $pdo->exec('INSERT INTO parcel_bbox (id, min_lon, max_lon, min_lat, max_lat) VALUES (2, 16.0, 16.1, 50.0, 50.1)');

        $ids = $pdo
            ->query('SELECT id FROM parcel_bbox WHERE max_lon >= 15.05 AND min_lon <= 15.5 AND max_lat >= 50.05 AND min_lat <= 50.5')
            ->fetchAll(PDO::FETCH_COLUMN);

        self::assertSame([1], $ids);
    }

    public function testTransactionKeepsTheWorkAndReturnsItsResult(): void
    {
        $database = new Database(Database::IN_MEMORY);

        $result = $database->transaction(function () use ($database): string {
            $database->pdo()->exec("INSERT INTO municipality (code, name) VALUES (1, 'A')");

            return 'done';
        });

        self::assertSame('done', $result);
        self::assertSame(1, (int) $database->pdo()->query('SELECT COUNT(*) FROM municipality')->fetchColumn());
    }

    public function testTransactionRollsBackWhenTheWorkThrows(): void
    {
        $database = new Database(Database::IN_MEMORY);

        try {
            $database->transaction(function () use ($database): void {
                $database->pdo()->exec("INSERT INTO municipality (code, name) VALUES (1, 'A')");

                throw new RuntimeException('boom');
            });
            self::fail('The exception must reach the caller.');
        } catch (RuntimeException $e) {
            self::assertSame('boom', $e->getMessage());
        }

        self::assertSame(0, (int) $database->pdo()->query('SELECT COUNT(*) FROM municipality')->fetchColumn());
    }

    public function testATransactionInsideATransactionIsPartOfTheOuterOne(): void
    {
        $database = new Database(Database::IN_MEMORY);

        try {
            $database->transaction(function () use ($database): void {
                // The inner step finishes without an error ...
                $database->transaction(function () use ($database): void {
                    $database->pdo()->exec("INSERT INTO municipality (code, name) VALUES (1, 'Jičín')");
                });

                // ... but the outer one fails afterwards, and takes the inner work with it.
                throw new RuntimeException('the second step failed');
            });
            self::fail('The exception should have left the transaction.');
        } catch (RuntimeException $e) {
            self::assertSame('the second step failed', $e->getMessage());
        }

        self::assertSame(0, (int) $database->pdo()->query('SELECT COUNT(*) FROM municipality')->fetchColumn());
        self::assertFalse($database->pdo()->inTransaction());
    }

    public function testATransactionInsideATransactionReturnsItsResult(): void
    {
        $database = new Database(Database::IN_MEMORY);

        $result = $database->transaction(
            fn (): string => $database->transaction(fn (): string => 'inner') . ' and outer',
        );

        self::assertSame('inner and outer', $result);
        self::assertFalse($database->pdo()->inTransaction());
    }

    public function testFileIsCreatedOnFirstUseAndCanBeReopened(): void
    {
        $dir = sys_get_temp_dir() . '/parcelmap-test-' . bin2hex(random_bytes(4));
        $path = $dir . '/nested/parcels.sqlite';

        try {
            $database = new Database($path);
            self::assertFileDoesNotExist($path, 'Creating the object alone must not touch the disk.');

            $database->pdo()->exec("INSERT INTO municipality (code, name) VALUES (1, 'A')");
            clearstatcache();
            self::assertSame(filesize($path), $database->sizeInBytes());
            self::assertFileDoesNotExist($path . '-wal', 'The database must not run in WAL mode.');
            unset($database);

            // Opening an existing database runs the schema again; it must not fail or lose data.
            $reopened = new Database($path);
            self::assertSame('A', $reopened->pdo()->query('SELECT name FROM municipality')->fetchColumn());
            unset($reopened);
        } finally {
            foreach (['', '-wal', '-shm'] as $suffix) {
                if (is_file($path . $suffix)) {
                    unlink($path . $suffix);
                }
            }
            rmdir($dir . '/nested');
            rmdir($dir);
        }
    }
}
