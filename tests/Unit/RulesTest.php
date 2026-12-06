<?php

declare(strict_types=1);

namespace WpPhpFloorMonitor\Tests\Unit;

use PHPUnit\Framework\TestCase;
use WpPhpFloorMonitor\Rules;
use WpPhpFloorMonitor\RunState;

final class RulesTest extends TestCase
{
    private function eval(RunState $s, string $week, ?float $share, ?string $core = '7.4'): string
    {
        return Rules::evaluateFloor($s, $week, $share, $core, '7.4', 5, 10, 2);
    }

    public function testWatchingApproachingReadyOverTwoWeeks(): void
    {
        $s = new RunState();
        $this->assertSame(Rules::WATCHING, $this->eval($s, '2026-11-23', 12.0));
        $this->assertSame(Rules::APPROACHING, $this->eval($s, '2026-11-30', 8.0));
        $this->assertSame(Rules::APPROACHING, $this->eval($s, '2026-12-07', 4.9));
        $this->assertSame(1, $s->consecutive);
        $this->assertSame(Rules::READY, $this->eval($s, '2026-12-14', 4.6));
        $this->assertSame(2, $s->consecutive);
    }

    public function testCountResetsWhenShareRises(): void
    {
        $s = new RunState();
        $this->eval($s, '2026-12-07', 4.9);
        $this->eval($s, '2026-12-14', 5.2);
        $this->assertSame(0, $s->consecutive);
        $this->assertSame(Rules::APPROACHING, $this->eval($s, '2026-12-21', 4.8));
        $this->assertSame(1, $s->consecutive);
    }

    public function testInvalidWeekNeitherAdvancesNorResets(): void
    {
        $s = new RunState();
        $this->eval($s, '2026-12-07', 4.9);
        $this->assertSame(Rules::INVALID, $this->eval($s, '2026-12-14', null));
        $this->assertSame(1, $s->consecutive);
        $this->assertSame(1, $s->invalidStreak);
        $this->assertSame(Rules::READY, $this->eval($s, '2026-12-21', 4.7));
        $this->assertSame(0, $s->invalidStreak);
    }

    public function testRerunInSameWeekCantCountTwice(): void
    {
        $s = new RunState();
        $this->eval($s, '2026-12-07', 4.9);
        $this->eval($s, '2026-12-07', 4.9);
        $this->eval($s, '2026-12-07', 4.8);
        $this->assertSame(1, $s->consecutive);
    }

    public function testRerunReEvaluatesFromLatestReading(): void
    {
        $s = new RunState();
        $this->eval($s, '2026-11-30', 4.9);
        $this->eval($s, '2026-12-07', 4.8);
        $this->assertSame(2, $s->consecutive);
        // Same week, corrected reading above the threshold: the week no longer counts.
        $this->eval($s, '2026-12-07', 5.5);
        $this->assertSame(0, $s->consecutive);
        // ...and back below: counts again from the base, not from zero.
        $this->eval($s, '2026-12-07', 4.8);
        $this->assertSame(2, $s->consecutive);
    }

    public function testInvalidRunsInSameWeekCountOnceTowardsAlert(): void
    {
        $s = new RunState();
        $this->eval($s, '2026-12-07', null);
        $this->eval($s, '2026-12-07', null);
        $this->assertSame(1, $s->invalidStreak);
        $this->eval($s, '2026-12-14', null);
        $this->eval($s, '2026-12-21', null);
        $this->assertTrue(Rules::shouldAlert($s));
    }

    public function testCoreDroppedOverridesShare(): void
    {
        $s = new RunState();
        $this->assertSame(Rules::CORE_DROPPED, $this->eval($s, '2026-12-07', 40.0, '8.0'));
        $this->assertSame(Rules::CORE_DROPPED, $this->eval($s, '2026-12-14', null, '8.0'));
    }

    public function testCoreUnknownSkipsCoreRule(): void
    {
        $s = new RunState();
        $this->assertSame(Rules::WATCHING, $this->eval($s, '2026-12-07', 40.0, null));
    }

    public function testChangingFloorResetsCount(): void
    {
        $s = new RunState();
        Rules::setFloor($s, '7.4');
        $this->eval($s, '2026-12-07', 4.0);
        Rules::setFloor($s, '8.0');
        $this->assertSame(0, $s->consecutive);
        $this->assertSame('8.0', $s->floor);
    }

    public function testCeilingEmergingThenAdopted(): void
    {
        $s = new RunState();
        $c = ['version' => '8.5', 'notice_above_percent' => 1, 'ready_above_percent' => 5, 'consecutive_weeks' => 2];
        $this->assertSame(Rules::CEILING_NONE, Rules::evaluateCeiling($s, '2026-11-30', 0.5, $c));
        $this->assertSame(Rules::CEILING_EMERGING, Rules::evaluateCeiling($s, '2026-12-07', 5.5, $c));
        $this->assertSame(Rules::CEILING_ADOPTED, Rules::evaluateCeiling($s, '2026-12-14', 6.0, $c));
        // Changing the ceiling version starts again.
        $c['version'] = '8.6';
        $this->assertSame(Rules::CEILING_NONE, Rules::evaluateCeiling($s, '2026-12-21', 0.2, $c));
        $this->assertSame(0, $s->ceiling['consecutive']);
    }
}
