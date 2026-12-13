<?php

declare(strict_types=1);

namespace ParcelMap\Tests\Import;

use ParcelMap\Domain\CadastralUnitOutline;
use ParcelMap\Domain\Parcel;
use ParcelMap\Import\CpxFormatException;
use ParcelMap\Import\CpxReader;
use PHPUnit\Framework\TestCase;

/**
 * Reads tests/fixtures/cpx-sample.xml, a real cut-out of the file for the
 * cadastral unit Jicin: the unit outline (simplified to a square), three
 * parcels and one boundary line that the reader has to skip.
 */
final class CpxReaderTest extends TestCase
{
    private const FIXTURE = __DIR__ . '/../fixtures/cpx-sample.xml';

    /** @var list<string> */
    private array $temporaryFiles = [];

    protected function tearDown(): void
    {
        foreach ($this->temporaryFiles as $file) {
            unlink($file);
        }
    }

    public function testYieldsTheOutlineAndTheParcelsAndSkipsEverythingElse(): void
    {
        $features = iterator_to_array((new CpxReader())->read(self::FIXTURE), false);

        // The fixture has five features; the fifth is a CadastralBoundary.
        self::assertCount(4, $features);
        self::assertInstanceOf(CadastralUnitOutline::class, $features[0]);
        self::assertContainsOnlyInstancesOf(Parcel::class, array_slice($features, 1));
    }

    public function testReadsTheOutlineOfTheUnit(): void
    {
        $outline = $this->readFixture()['outline'];

        self::assertSame(659541, $outline->code);
        self::assertSame('Jičín', $outline->name);
        self::assertSame(
            // One polygon with one ring; the file says "50.40 15.30 ...", i.e. latitude first.
            [[[[15.30, 50.40], [15.42, 50.40], [15.42, 50.48], [15.30, 50.48], [15.30, 50.40]]]],
            $outline->polygons,
        );
    }

    public function testReadsABuildingParcel(): void
    {
        $parcel = $this->readFixture()['parcels'][99632534010];

        self::assertSame('st. 4678', $parcel->label);
        self::assertSame(5, $parcel->areaM2);
        self::assertSame('BuiltUpArea', $parcel->landType);
        self::assertNull($parcel->landUse, 'landUse is xsi:nil in the file');
        self::assertSame(4488897, $parcel->buildingId);
        self::assertSame('2026-02-06T11:06:38Z', $parcel->changedAt);
        self::assertSame(659541, $parcel->cadastralUnitCode);
        self::assertSame(572659, $parcel->municipalityCode);
        self::assertSame('Jičín', $parcel->municipalityName);

        self::assertCount(1, $parcel->rings);
        self::assertCount(8, $parcel->rings[0]);
    }

    public function testSwapsLatitudeAndLongitude(): void
    {
        $parcel = $this->readFixture()['parcels'][99632534010];

        // In the file: "50.4524508 15.3782677 ..." and "50.4524355 15.3782366".
        self::assertSame([15.3782677, 50.4524508], $parcel->rings[0][0]);
        self::assertSame($parcel->rings[0][0], $parcel->rings[0][7], 'a ring ends where it starts');
        self::assertSame([15.3782366, 50.4524355], $parcel->referencePoint);
    }

    public function testReadsAParcelWithAHole(): void
    {
        $parcel = $this->readFixture()['parcels'][61816674010];

        self::assertSame('1854/36', $parcel->label);
        self::assertSame(132, $parcel->areaM2);
        self::assertSame('Garden', $parcel->landType);
        self::assertNull($parcel->landUse);
        self::assertNull($parcel->buildingId);
        self::assertSame('2022-09-23T17:01:34Z', $parcel->changedAt);
        self::assertSame(659541, $parcel->cadastralUnitCode);
        self::assertSame(572659, $parcel->municipalityCode);

        self::assertCount(2, $parcel->rings, 'outer boundary and one hole');
        self::assertCount(5, $parcel->rings[0]);
        self::assertCount(5, $parcel->rings[1]);
        self::assertSame([15.3685024, 50.4457486], $parcel->rings[0][0]);
        self::assertSame([15.3683535, 50.4456946], $parcel->rings[1][0]);
    }

    public function testReadsAParcelWithALandUse(): void
    {
        $parcel = $this->readFixture()['parcels'][104201967010];

        self::assertSame('2388', $parcel->label);
        self::assertSame(125, $parcel->areaM2);
        self::assertSame('OtherArea', $parcel->landType);
        self::assertSame('OtherArea', $parcel->landUse);
        self::assertNull($parcel->buildingId);
        self::assertSame('2026-10-20T13:06:34Z', $parcel->changedAt);
        self::assertSame(659541, $parcel->cadastralUnitCode);
        self::assertSame(572659, $parcel->municipalityCode);

        self::assertCount(1, $parcel->rings);
        self::assertCount(14, $parcel->rings[0]);
    }

    public function testIgnoresCoordinateListsOutsideTheParcelGeometry(): void
    {
        // The label arrow of a parcel is drawn along a line that is stored inside the parcel
        // feature as one more gml:posList. It must not end up in the shape of the parcel.
        $xml = str_replace(
            '<cuzk:arrowLineGeometry />',
            '<cuzk:arrowLineGeometry><gml:Curve gml:id="A.1"><gml:segments><gml:LineStringSegment>'
                . '<gml:posList>50.1 15.1 50.2 15.2</gml:posList>'
                . '</gml:LineStringSegment></gml:segments></gml:Curve></cuzk:arrowLineGeometry>',
            (string) file_get_contents(self::FIXTURE),
            $replacements,
        );
        self::assertSame(1, $replacements);

        $parcel = $this->read($this->temporaryFile($xml))['parcels'][99632534010];

        self::assertCount(1, $parcel->rings);
        self::assertCount(8, $parcel->rings[0]);
    }

    public function testBrokenXmlIsReportedWithTheFileName(): void
    {
        // Cut the file in the middle of the second parcel, as an interrupted download would.
        $xml = (string) file_get_contents(self::FIXTURE);
        $file = $this->temporaryFile(substr($xml, 0, (int) strpos($xml, '<cp:label>1854/36')));

        $this->expectException(CpxFormatException::class);
        $this->expectExceptionMessage(basename($file));

        iterator_to_array((new CpxReader())->read($file), false);
    }

    public function testAnXmlFileThatIsNotCpxIsRefused(): void
    {
        $file = $this->temporaryFile('<?xml version="1.0"?><html><body>Service unavailable</body></html>');

        $this->expectException(CpxFormatException::class);
        $this->expectExceptionMessage('not a CPX file');

        iterator_to_array((new CpxReader())->read($file), false);
    }

    public function testAMissingFileIsReported(): void
    {
        $this->expectException(CpxFormatException::class);
        $this->expectExceptionMessage('no-such-file.xml');

        iterator_to_array((new CpxReader())->read(__DIR__ . '/no-such-file.xml'), false);
    }

    public function testAParcelWithoutGeometryIsReportedWithItsId(): void
    {
        $xml = (string) file_get_contents(self::FIXTURE);
        $xml = (string) preg_replace('~<cp:geometry>\s*<gml:Polygon gml:id="P\.CPX\.99632534010".*?</cp:geometry>~s', '', $xml, 1, $replacements);
        self::assertSame(1, $replacements);

        $this->expectException(CpxFormatException::class);
        $this->expectExceptionMessage('CPX.99632534010');

        iterator_to_array((new CpxReader())->read($this->temporaryFile($xml)), false);
    }

    /**
     * @return array{outline: CadastralUnitOutline, parcels: array<int, Parcel>}
     */
    private function readFixture(): array
    {
        return $this->read(self::FIXTURE);
    }

    /**
     * @return array{outline: CadastralUnitOutline, parcels: array<int, Parcel>} parcels keyed by id
     */
    private function read(string $file): array
    {
        $outline = null;
        $parcels = [];

        foreach ((new CpxReader())->read($file) as $feature) {
            if ($feature instanceof CadastralUnitOutline) {
                $outline = $feature;
            } else {
                $parcels[$feature->id] = $feature;
            }
        }

        self::assertNotNull($outline);

        return ['outline' => $outline, 'parcels' => $parcels];
    }

    private function temporaryFile(string $contents): string
    {
        $file = sys_get_temp_dir() . '/parcelmap-test-' . bin2hex(random_bytes(4)) . '.xml';
        file_put_contents($file, $contents);
        $this->temporaryFiles[] = $file;

        return $file;
    }
}
