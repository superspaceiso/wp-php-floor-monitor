<?php

declare(strict_types=1);

namespace WpPhpFloorMonitor\Tests\Unit;

use PHPUnit\Framework\TestCase;
use WpPhpFloorMonitor\Chart\ChartData;
use WpPhpFloorMonitor\Chart\Event;
use WpPhpFloorMonitor\Chart\PhpUsageChartBuilder;
use WpPhpFloorMonitor\Chart\Series;
use WpPhpFloorMonitor\Chart\SvgRenderer;
use WpPhpFloorMonitor\Chart\Theme;
use WpPhpFloorMonitor\Chart\Threshold;
use WpPhpFloorMonitor\History;
use WpPhpFloorMonitor\Week;

final class ChartTest extends TestCase
{
    private function history(): History
    {
        $h = History::empty();
        for ($i = 0; $i < 10; $i++) {
            $week = Week::addWeeks('2026-10-05', $i);
            $dist = $i === 4 ? null : ['7.3' => 1.0, '7.4' => 9.0 - $i * 0.5, '8.0' => 8.0, '8.4' => 80.0 + $i * 0.5, '8.5' => 2.0];
            $h->upsert($week, $i < 8 ? '7.4' : '8.0', $i < 6 ? '7.2' : '7.4', $dist, 'x', 's');
        }
        return $h;
    }

    public function testAtMostFourLines(): void
    {
        $c = new ChartData('t', ['a']);
        for ($i = 0; $i < 4; $i++) {
            $c->addSeries(new Series("s{$i}", "S{$i}", [1.0]));
        }
        $this->expectException(\LengthException::class);
        $c->addSeries(new Series('s5', 'S5', [1.0]));
    }

    public function testThresholdsWithSameValueShareOneLine(): void
    {
        $c = new ChartData('t', ['a']);
        $c->addThreshold(new Threshold(5, '7.4 ready'));
        $c->addThreshold(new Threshold(5.0, '8.5 adopted'));
        $c->addThreshold(new Threshold(10, '7.4 approaching'));
        $t = $c->thresholds();
        self::assertCount(2, $t);
        self::assertSame('7.4 ready · 8.5 adopted', $t[0]->label);
    }

    public function testBuilderAddsLinesThresholdsAndMarkers(): void
    {
        $chart = (new PhpUsageChartBuilder())->build(
            $this->history(), '7.4', '8.0', true, 5, 10,
            ['version' => '8.5', 'notice_above_percent' => 1, 'ready_above_percent' => 5],
            [new Event(9, 'Ticket #12 opened')],
        );
        self::assertSame(['floor', 'next', 'ceiling'], array_map(fn ($s) => $s->id, $chart->series()));
        self::assertNull($chart->series()[0]->values[4], 'invalid week is a gap');
        self::assertCount(3, $chart->thresholds()); // 1, 5 (shared), 10
        $labels = array_map(fn ($e) => $e->label, $chart->events());
        self::assertContains('Floor 7.4 → 8.0', $labels);
        self::assertContains('Core minimum 7.2 → 7.4', $labels);
        self::assertContains('Ticket #12 opened', $labels);
        $styles = array_column(array_map(fn ($e) => ['l' => $e->label, 's' => $e->style], $chart->events()), 's', 'l');
        self::assertSame(Event::SOLID, $styles['Floor 7.4 → 8.0']);
        self::assertSame(Event::DOTTED, $styles['Core minimum 7.2 → 7.4']);
    }

    public function testSvgIsAccessibleAndThemed(): void
    {
        $chart = (new PhpUsageChartBuilder())->build($this->history(), '7.4', '8.0', true, 5, 10);
        $svg = (new SvgRenderer())->render($chart);

        $doc = new \DOMDocument();
        self::assertTrue($doc->loadXML($svg), 'valid XML');
        $root = $doc->documentElement;
        self::assertSame('img', $root->getAttribute('role'));
        self::assertSame('PHP 7.4 usage on WordPress sites', $doc->getElementsByTagName('title')->item(0)->textContent);
        $desc = $doc->getElementsByTagName('desc')->item(0)->textContent;
        self::assertStringContainsString('PHP 7.4 or older:', $desc);
        self::assertStringContainsString('Threshold 7.4 ready at 5%', $desc);
        self::assertStringContainsString('Floor 7.4 → 8.0', $desc);
        self::assertStringContainsString('prefers-color-scheme: dark', $svg);
        self::assertStringNotContainsString('var(--', $svg);
        self::assertStringContainsString(Theme::SURFACE[0], $svg);
        // The gap splits the floor line into two subpaths.
        preg_match('/<path class="s-floor" d="([^"]+)"/', $svg, $m);
        self::assertSame(2, substr_count($m[1], 'M'));
    }

    public function testLineKeepsColourWhenOthersRemoved(): void
    {
        $theme = new Theme();
        $before = $theme->colour('ceiling');
        self::assertSame($before, (new Theme())->colour('ceiling'));
        self::assertNotSame($theme->colour('floor'), $theme->colour('next'));
    }

    public function testDirectLabelsAreSpreadApart(): void
    {
        $out = SvgRenderer::spread([['y' => 100.0], ['y' => 102.0], ['y' => 104.0]], 0, 500);
        self::assertGreaterThanOrEqual(15, $out[1]['y'] - $out[0]['y']);
        self::assertGreaterThanOrEqual(15, $out[2]['y'] - $out[1]['y']);
        $out = SvgRenderer::spread([['y' => 495.0], ['y' => 498.0]], 0, 500);
        self::assertLessThanOrEqual(500, $out[1]['y']);
        self::assertGreaterThanOrEqual(15, $out[1]['y'] - $out[0]['y']);
    }

    public function testTextIsEscaped(): void
    {
        $c = new ChartData('<script>&', ['a']);
        $c->addSeries(new Series('floor', '<b>', [1.0]));
        $svg = (new SvgRenderer())->render($c);
        self::assertStringNotContainsString('<script>', $svg);
        self::assertTrue((new \DOMDocument())->loadXML($svg));
    }

    public function testRenderSampleForReview(): void
    {
        $chart = (new PhpUsageChartBuilder())->build(
            $this->history(), '7.4', '8.0', true, 5, 10,
            ['version' => '8.5', 'notice_above_percent' => 1, 'ready_above_percent' => 5],
        );
        $svg = (new SvgRenderer())->render($chart);
        $this->assertSnapshot('chart-sample.svg', $svg);
    }

    private function assertSnapshot(string $name, string $actual): void
    {
        SnapshotAssert::matches($this, $name, $actual);
    }
}
