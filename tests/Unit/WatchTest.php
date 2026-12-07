<?php

declare(strict_types=1);

namespace WpPhpFloorMonitor\Tests\Unit;

use PHPUnit\Framework\TestCase;
use WpPhpFloorMonitor\Config;
use WpPhpFloorMonitor\Rules;
use WpPhpFloorMonitor\Watch;

/**
 * The floor and the ceiling are both watches: the same rules, in opposite directions.
 */
final class WatchTest extends TestCase
{
    private static function floor(): Watch
    {
        return Watch::floor('7.4', Config::fromArray(['floor' => '7.4']));
    }

    private static function ceiling(): Watch
    {
        return Watch::ceiling(['version' => '8.5', 'notice_above_percent' => 1, 'ready_above_percent' => 5, 'consecutive_weeks' => 2]);
    }

    public function testFloorWatchingApproachingReady(): void
    {
        $w = self::floor();
        $this->assertSame(Rules::WATCHING, $w->state(12.0, 0, '7.4'));
        $this->assertSame(Rules::APPROACHING, $w->state(8.0, 0, '7.4'));
        $this->assertSame(Rules::APPROACHING, $w->state(4.9, 1, '7.4'));
        $this->assertSame(Rules::READY, $w->state(4.6, 2, '7.4'));
    }

    public function testNoDataIsInvalid(): void
    {
        $this->assertSame(Rules::INVALID, self::floor()->state(null, 2, '7.4'));
        $this->assertSame(Rules::INVALID, self::ceiling()->state(null, 2, '7.4'));
    }

    public function testCoreDroppedOverridesShareOnTheFloorOnly(): void
    {
        $this->assertSame(Rules::CORE_DROPPED, self::floor()->state(40.0, 0, '8.0'));
        $this->assertSame(Rules::CORE_DROPPED, self::floor()->state(null, 0, '8.0'));
        $this->assertSame(Rules::WATCHING, self::floor()->state(40.0, 0, null));
        $this->assertSame(Rules::CEILING_NONE, self::ceiling()->state(0.5, 0, '9.0'));
    }

    public function testCeilingEmergingThenAdopted(): void
    {
        $w = self::ceiling();
        $this->assertSame(Rules::CEILING_NONE, $w->state(0.5, 0, null));
        $this->assertSame(Rules::CEILING_EMERGING, $w->state(1.0, 0, null));
        $this->assertSame(Rules::CEILING_EMERGING, $w->state(5.5, 1, null));
        $this->assertSame(Rules::CEILING_ADOPTED, $w->state(6.0, 2, null));
    }

    public function testSharesAndWhichWeeksCountGoOppositeWays(): void
    {
        $dist = ['7.3' => 1.0, '7.4' => 3.0, '8.4' => 90.0, '8.5' => 6.0];
        $this->assertEqualsWithDelta(4.0, self::floor()->share($dist), 0.001);
        $this->assertTrue(self::floor()->counts($dist)); // 4% is below 5%
        $this->assertEqualsWithDelta(6.0, self::ceiling()->share($dist), 0.001);
        $this->assertTrue(self::ceiling()->counts($dist)); // 6% is at or above 5%
        $this->assertFalse(self::ceiling()->counts(['8.4' => 96.0, '8.5' => 4.0]));
    }

    public function testTriggerSentences(): void
    {
        $f = self::floor();
        $this->assertSame('PHP 7.4 and older has been below 5% for 2 consecutive weeks (4.9%, 4.6%).', $f->trigger(Rules::READY, 4.6, 2, [6.0, 4.9, 4.6], '7.4'));
        $this->assertSame('PHP 7.4 and older is down to 8.6% of WordPress sites, under the 10% warning threshold.', $f->trigger(Rules::APPROACHING, 8.6, 0, [8.6], '7.4'));
        $this->assertSame('PHP 7.4 and older is on 18.9% of WordPress sites.', $f->trigger(Rules::WATCHING, 18.9, 0, [18.9], '7.4'));
        $this->assertSame("WordPress core now requires PHP 8.0, above this project's floor of PHP 7.4.", $f->trigger(Rules::CORE_DROPPED, 20.0, 0, [], '8.0'));
        $this->assertSame('No valid PHP usage data this week.', $f->trigger(Rules::INVALID, null, 0, [], null));

        $c = self::ceiling();
        $this->assertSame('PHP 8.5 and newer has been at or above 5% for 2 consecutive weeks (5.2%, 6.0%).', $c->trigger(Rules::CEILING_ADOPTED, 6.0, 2, [0.3, 5.2, 6.0], null));
        $this->assertSame('PHP 8.5 and newer has reached 1.2% of WordPress sites, past the 1% notice threshold.', $c->trigger(Rules::CEILING_EMERGING, 1.2, 0, [1.2], null));
        $this->assertSame('PHP 8.5 and newer is on 0.3% of WordPress sites.', $c->trigger(Rules::CEILING_NONE, 0.3, 0, [0.3], null));
    }

    public function testTicketScopesKeepTheExistingKeyFormat(): void
    {
        $this->assertSame('7.4', self::floor()->ticketScope());
        $this->assertSame('ceiling-8.5', self::ceiling()->ticketScope());
    }
}
