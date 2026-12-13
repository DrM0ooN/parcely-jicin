<?php

declare(strict_types=1);

namespace ParcelMap\Tests\Tiles;

use InvalidArgumentException;
use ParcelMap\Tiles\ZoomPolicy;
use PHPUnit\Framework\TestCase;

final class ZoomPolicyTest extends TestCase
{
    public function testAPixelAtZoom13ShowsAboutSixMetresInJicin(): void
    {
        // Computed separately: 40075016.686 m * cos(50.4 deg) / (512 * 2^13).
        self::assertEqualsWithDelta(6.0903, (new ZoomPolicy())->metresPerPixel(13), 0.0001);
    }

    public function testAPixelShowsTwiceAsMuchGroundOneZoomFurtherOut(): void
    {
        $policy = new ZoomPolicy();

        self::assertEqualsWithDelta(2 * $policy->metresPerPixel(13), $policy->metresPerPixel(12), 1e-9);
    }

    public function testFromTheFullDetailZoomOnEveryParcelIsIncluded(): void
    {
        $policy = new ZoomPolicy(minZoom: 8, maxZoom: 16, allParcelsFromZoom: 14);

        self::assertSame(0, $policy->minimumParcelAreaM2(14));
        self::assertSame(0, $policy->minimumParcelAreaM2(15));
        self::assertSame(0, $policy->minimumParcelAreaM2(16));
    }

    public function testBelowItAParcelMustCoverTheGivenNumberOfPixels(): void
    {
        $policy = new ZoomPolicy(allParcelsFromZoom: 14, minParcelPixels: 4.0);

        // One pixel at zoom 13 is 6.09 m wide, so 37.09 m2; four of them are 148 m2.
        self::assertSame(148, $policy->minimumParcelAreaM2(13));
    }

    public function testTheThresholdGrowsFourTimesWithEveryZoomLevelOut(): void
    {
        $policy = new ZoomPolicy(allParcelsFromZoom: 14, minParcelPixels: 4.0);

        self::assertEqualsWithDelta(4 * 148.37, $policy->minimumParcelAreaM2(12), 1.0);
        self::assertEqualsWithDelta(16 * 148.37, $policy->minimumParcelAreaM2(11), 1.0);
        self::assertEqualsWithDelta(64 * 148.37, $policy->minimumParcelAreaM2(10), 1.0);
    }

    public function testTheLastZoomIsNotSimplified(): void
    {
        $policy = new ZoomPolicy(maxZoom: 16, simplifyTolerance: 1.0);

        self::assertSame(1.0, $policy->simplifyToleranceAt(10));
        self::assertSame(1.0, $policy->simplifyToleranceAt(15));
        self::assertSame(0.0, $policy->simplifyToleranceAt(16));
    }

    public function testKnowsWhichZoomsHaveTiles(): void
    {
        $policy = new ZoomPolicy(minZoom: 8, maxZoom: 16);

        self::assertFalse($policy->covers(7));
        self::assertTrue($policy->covers(8));
        self::assertTrue($policy->covers(16));
        self::assertFalse($policy->covers(17));
    }

    public function testRefusesAZoomRangeTurnedUpsideDown(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new ZoomPolicy(minZoom: 12, maxZoom: 10);
    }
}
