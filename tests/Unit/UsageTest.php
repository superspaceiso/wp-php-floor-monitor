<?php

declare(strict_types=1);

namespace WpPhpFloorMonitor\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use WpPhpFloorMonitor\InvalidDataException;
use WpPhpFloorMonitor\Usage;

final class UsageTest extends TestCase
{
    private const string FIXTURES = __DIR__ . '/../fixtures/php-floor/';

    public function testShareIncludesEveryVersionAtOrBelowTheFloor(): void
    {
        $dist = Usage::validateStats(json_decode((string) file_get_contents(self::FIXTURES . 'stats-php.json'), true));
        // Recorded data: 4.4 through 7.4 add up to 18.9, out of a total of 99.998.
        $this->assertEqualsWithDelta(18.9 / 99.998 * 100, Usage::shareAtOrBelow($dist, '7.4'), 0.0001);
        // The synthetic approaching-week data: 5.6 + 7.0 + 7.1 + 7.2 + 7.3 + 7.4 = 8.6 of 100.
        $dist = Usage::validateStats(json_decode((string) file_get_contents(self::FIXTURES . 'stats-php-approaching.json'), true));
        $this->assertEqualsWithDelta(8.6, Usage::shareAtOrBelow($dist, '7.4'), 0.0001);
    }

    public function testShareIsNormalisedWhenTotalsArentOneHundred(): void
    {
        $dist = ['7.4' => 5.0, '8.0' => 90.0]; // total 95
        $this->assertEqualsWithDelta(5 / 95 * 100, Usage::shareAtOrBelow($dist, '7.4'), 0.0001);
    }

    public function testVersionsCompareNumericallyNotAsStrings(): void
    {
        $dist = ['7.9' => 10.0, '7.10' => 10.0, '8.0' => 80.0];
        // 7.10 > 7.9, so only 7.9 is at or below 7.9.
        $this->assertEqualsWithDelta(10.0, Usage::shareAtOrBelow($dist, '7.9'), 0.0001);
        $this->assertSame(['7.9', '7.10', '8.0'], array_keys(Usage::sortDist(['8.0' => 1, '7.10' => 1, '7.9' => 1])));
    }

    public function testFloorMissingFromDataStillCountsOlderVersions(): void
    {
        $dist = ['7.2' => 3.0, '7.3' => 2.0, '8.0' => 95.0];
        $this->assertEqualsWithDelta(5.0, Usage::shareAtOrBelow($dist, '7.4'), 0.0001);
    }

    public function testCeilingShare(): void
    {
        $dist = ['8.3' => 90.0, '8.4' => 7.0, '8.5' => 3.0];
        $this->assertEqualsWithDelta(10.0, Usage::shareAtOrAbove($dist, '8.4'), 0.0001);
    }

    /** @return iterable<string, array{mixed}> */
    public static function invalidStats(): iterable
    {
        yield 'empty object' => [[]];
        yield 'not an object' => ['nope'];
        yield 'list' => [[1, 2, 3]];
        yield 'non-numeric value' => [['7.4' => 'lots', '8.0' => 90]];
        yield 'negative value' => [['7.4' => -1, '8.0' => 100]];
        yield 'over 100' => [['7.4' => 101, '8.0' => 0]];
        yield 'total below 90' => [['7.4' => 10, '8.0' => 70]];
        yield 'total above 110' => [['7.4' => 50, '8.0' => 70]];
        yield 'non-version key' => [['7.4' => 10, 'other' => 90]];
        yield 'patch version key' => [['7.4.1' => 10, '8.0' => 90]];
        yield 'injection key' => [['@team' => 10, '8.0' => 90]];
    }

    #[DataProvider('invalidStats')]
    public function testInvalidStatsAreRejected(mixed $data): void
    {
        $this->expectException(InvalidDataException::class);
        Usage::validateStats($data);
    }

    public function testEmptyAndMalformedFixturesAreRejected(): void
    {
        foreach (['stats-php-empty.json', 'stats-php-malformed.json'] as $file) {
            try {
                Usage::validateStats(json_decode((string) file_get_contents(self::FIXTURES . $file), true));
                self::fail("{$file} should be rejected");
            } catch (InvalidDataException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testCoreMinimumIsTheHighestAcrossOffers(): void
    {
        $data = json_decode((string) file_get_contents(self::FIXTURES . 'version-check-core-8.0.json'), true);
        $this->assertSame('8.0', Usage::coreMinimum($data));
        $data = json_decode((string) file_get_contents(self::FIXTURES . 'version-check.json'), true);
        // Recorded data: offers range from 5.2.4 to 7.4.
        $this->assertSame('7.4', Usage::coreMinimum($data));
    }

    public function testCoreMinimumMissingField(): void
    {
        $this->assertNull(Usage::coreMinimum(['offers' => [['version' => '6.9']]]));
        $this->assertNull(Usage::coreMinimum(null));
        $this->assertNull(Usage::coreMinimum(['offers' => 'x']));
    }
}
