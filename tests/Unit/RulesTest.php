<?php

declare(strict_types=1);

namespace WpPhpFloorMonitor\Tests\Unit;

use PHPUnit\Framework\TestCase;
use WpPhpFloorMonitor\Rules;

final class RulesTest extends TestCase
{
    private function floor(?float $share, int $weeksBelow, ?string $core = '7.4'): string
    {
        return Rules::floorState($share, $core, '7.4', $weeksBelow, 10, 2);
    }

    public function testWatchingApproachingReady(): void
    {
        $this->assertSame(Rules::WATCHING, $this->floor(12.0, 0));
        $this->assertSame(Rules::APPROACHING, $this->floor(8.0, 0));
        $this->assertSame(Rules::APPROACHING, $this->floor(4.9, 1));
        $this->assertSame(Rules::READY, $this->floor(4.6, 2));
    }

    public function testNoDataIsInvalid(): void
    {
        $this->assertSame(Rules::INVALID, $this->floor(null, 2));
    }

    public function testCoreDroppedOverridesShare(): void
    {
        $this->assertSame(Rules::CORE_DROPPED, $this->floor(40.0, 0, '8.0'));
        $this->assertSame(Rules::CORE_DROPPED, $this->floor(null, 0, '8.0'));
    }

    public function testCoreUnknownSkipsCoreRule(): void
    {
        $this->assertSame(Rules::WATCHING, $this->floor(40.0, 0, null));
    }

    public function testCeilingEmergingThenAdopted(): void
    {
        $c = ['version' => '8.5', 'notice_above_percent' => 1, 'ready_above_percent' => 5, 'consecutive_weeks' => 2];
        $this->assertSame(Rules::CEILING_NONE, Rules::ceilingState(0.5, 0, $c));
        $this->assertSame(Rules::CEILING_EMERGING, Rules::ceilingState(5.5, 1, $c));
        $this->assertSame(Rules::CEILING_ADOPTED, Rules::ceilingState(6.0, 2, $c));
        $this->assertSame(Rules::INVALID, Rules::ceilingState(null, 2, $c));
    }
}
