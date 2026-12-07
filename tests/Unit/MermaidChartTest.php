<?php

declare(strict_types=1);

namespace WpPhpFloorMonitor\Tests\Unit;

use PHPUnit\Framework\TestCase;
use WpPhpFloorMonitor\Config;
use WpPhpFloorMonitor\History;
use WpPhpFloorMonitor\MermaidChart;
use WpPhpFloorMonitor\Watch;
use WpPhpFloorMonitor\Week;

final class MermaidChartTest extends TestCase
{
    private const array CEILING = ['version' => '8.5', 'notice_above_percent' => 1, 'ready_above_percent' => 5, 'consecutive_weeks' => 2];

    private static function floor(): Watch
    {
        return Watch::floor('7.4', Config::fromArray(['floor' => '7.4']));
    }

    private function history(int $weeks = 12): History
    {
        $h = History::empty();
        for ($i = 0; $i < $weeks; $i++) {
            $week = Week::addWeeks('2026-09-21', $i);
            $dist = $i === 4 ? null : ['7.3' => 1.0, '7.4' => 9.0 - ($i % 12) * 0.5, '8.0' => 8.0, '8.4' => 80.0 + ($i % 12) * 0.5, '8.5' => 2.0];
            $h->upsert($week, $i < 8 ? '7.4' : '8.0', $i < 6 ? '7.2' : '7.4', $dist, 'x', 's');
        }
        return $h;
    }

    public function testSample(): void
    {
        $chart = (string) MermaidChart::render($this->history(), self::floor(), Watch::ceiling(self::CEILING), '8.0');
        SnapshotAssert::matches($this, 'chart-sample.md', $chart . "\n");
    }

    public function testNoDataWeeksAreLeftOutAndEveryLineHasOneValuePerWeek(): void
    {
        $chart = (string) MermaidChart::render($this->history(), self::floor(), Watch::ceiling(self::CEILING), '8.0');
        $this->assertStringNotContainsString('"26-10-19"', $chart); // week 4 had no data
        $weeks = count(explode(', ', self::capture('/x-axis \[(.*)\]/', $chart)));
        $this->assertSame(11, $weeks);
        preg_match_all('/^    line \[(.*)\]$/m', $chart, $lines);
        $this->assertCount(6, $lines[1]); // floor, next, ceiling, then 1%, 5% (shared) and 10%
        foreach ($lines[1] as $line) {
            $this->assertCount($weeks, explode(', ', $line));
        }
        // One colour per line, in order.
        $this->assertCount(6, explode(', ', self::capture('/"plotColorPalette": "([^"]+)"/', $chart)));
    }

    public function testKeyNamesEachLineAndSharedThresholds(): void
    {
        $chart = (string) MermaidChart::render($this->history(), self::floor(), Watch::ceiling(self::CEILING), '8.0');
        $this->assertStringContainsString('Blue: PHP 7.4 or older · orange: PHP 8.0 or older · teal: PHP 8.5 or newer', $chart);
        $this->assertStringContainsString('grey: 1% (8.5 emerging), 5% (7.4 ready, 8.5 adopted), 10% (7.4 approaching)', $chart);
        $this->assertStringContainsString('Floor 7.4 → 8.0 in the week of 2026-11-16', $chart);
        $this->assertStringContainsString('Core minimum 7.2 → 7.4 in the week of 2026-11-02', $chart);
    }

    public function testShowsAtMostAYear(): void
    {
        $chart = (string) MermaidChart::render($this->history(70), self::floor());
        $this->assertCount(MermaidChart::MAX_WEEKS, explode(', ', self::capture('/x-axis \[(.*)\]/', $chart)));
    }

    public function testLongChartsNameMonthsAndLeaveOtherWeeksBlankButDistinct(): void
    {
        $chart = (string) MermaidChart::render($this->history(20), self::floor());
        $labels = array_map(
            fn(string $l): string => trim($l, '"'),
            explode(', ', self::capture('/x-axis \[(.*)\]/', $chart)),
        );
        $this->assertCount(19, $labels);
        $this->assertCount(19, array_unique($labels));
        // Starts 2026-09-21, part-way through September, so September isn't named.
        $named = array_values(array_filter($labels, fn(string $l): bool => trim($l, "\u{200B}") !== ''));
        $this->assertSame(['Oct 26', 'Nov', 'Dec', 'Jan 27', 'Feb'], $named);
    }

    public function testNothingToDrawWithoutData(): void
    {
        $h = History::empty();
        $h->upsert('2026-12-07', '7.4', null, null, 'x', 's');
        $this->assertNull(MermaidChart::render($h, self::floor()));
    }
    private static function capture(string $pattern, string $subject): string
    {
        if (preg_match($pattern, $subject, $m) !== 1) {
            self::fail("No match for {$pattern}");
        }
        return $m[1];
    }
}
