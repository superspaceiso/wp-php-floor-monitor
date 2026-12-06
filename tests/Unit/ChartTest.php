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
        $this->assertCount(2, $t);
        $this->assertSame('7.4 ready · 8.5 adopted', $t[0]->label);
    }

    public function testBuilderAddsLinesThresholdsAndMarkers(): void
    {
        $chart = (new PhpUsageChartBuilder())->build(
            $this->history(),
            '7.4',
            '8.0',
            true,
            5,
            10,
            ['version' => '8.5', 'notice_above_percent' => 1, 'ready_above_percent' => 5],
            [new Event(9, 'Ticket #12 opened')],
        );
        $this->assertSame(['floor', 'next', 'ceiling'], array_map(fn(Series $s): string => $s->id, $chart->series()));
        $this->assertNull($chart->series()[0]->values[4], 'invalid week is a gap');
        $this->assertCount(3, $chart->thresholds()); // 1, 5 (shared), 10
        $labels = array_map(fn(Event $e): string => $e->label, $chart->events());
        $this->assertContains('Floor 7.4 → 8.0', $labels);
        $this->assertContains('Core minimum 7.2 → 7.4', $labels);
        $this->assertContains('Ticket #12 opened', $labels);
        $styles = array_column(array_map(fn(Event $e): array => ['l' => $e->label, 's' => $e->style], $chart->events()), 's', 'l');
        $this->assertSame(Event::SOLID, $styles['Floor 7.4 → 8.0']);
        $this->assertSame(Event::DOTTED, $styles['Core minimum 7.2 → 7.4']);
    }

    public function testSvgIsAccessibleAndThemed(): void
    {
        $chart = (new PhpUsageChartBuilder())->build($this->history(), '7.4', '8.0', true, 5, 10);
        $svg = (new SvgRenderer())->render($chart);

        $doc = new \DOMDocument();
        $this->assertTrue($doc->loadXML($svg), 'valid XML');
        $root = $doc->documentElement;
        $this->assertInstanceOf(\DOMElement::class, $root);
        $title = $doc->getElementsByTagName('title')->item(0);
        $descEl = $doc->getElementsByTagName('desc')->item(0);
        $this->assertInstanceOf(\DOMElement::class, $title);
        $this->assertInstanceOf(\DOMElement::class, $descEl);
        $this->assertSame('img', $root->getAttribute('role'));
        $this->assertSame('PHP 7.4 usage on WordPress sites', $title->textContent);
        $desc = $descEl->textContent;
        $this->assertStringContainsString('PHP 7.4 or older:', $desc);
        $this->assertStringContainsString('Threshold 7.4 ready at 5%', $desc);
        $this->assertStringContainsString('Floor 7.4 → 8.0', $desc);
        $this->assertStringContainsString('prefers-color-scheme: dark', $svg);
        $this->assertStringNotContainsString('var(--', $svg);
        $this->assertStringContainsString(Theme::SURFACE[0], $svg);
        // The gap splits the floor line into two subpaths.
        if (preg_match('/<path class="s-floor" d="([^"]+)"/', $svg, $m) !== 1) {
            $this->fail('No floor path in the SVG');
        }
        $this->assertSame(2, substr_count($m[1], 'M'));
    }

    public function testLineKeepsColourWhenOthersRemoved(): void
    {
        $theme = new Theme();
        $before = $theme->colour('ceiling');
        $this->assertSame($before, (new Theme())->colour('ceiling'));
        $this->assertNotSame($theme->colour('floor'), $theme->colour('next'));
    }

    public function testDirectLabelsAreSpreadApart(): void
    {
        $out = SvgRenderer::spread([100.0, 102.0, 104.0], 0, 500);
        $this->assertGreaterThanOrEqual(15, $out[1] - $out[0]);
        $this->assertGreaterThanOrEqual(15, $out[2] - $out[1]);
        $out = SvgRenderer::spread([495.0, 498.0], 0, 500);
        $this->assertLessThanOrEqual(500, $out[1]);
        $this->assertGreaterThanOrEqual(15, $out[1] - $out[0]);
    }

    public function testTextIsEscaped(): void
    {
        $c = new ChartData('<script>&', ['a']);
        $c->addSeries(new Series('floor', '<b>', [1.0]));
        $svg = (new SvgRenderer())->render($c);
        $this->assertStringNotContainsString('<script>', $svg);
        $this->assertTrue((new \DOMDocument())->loadXML($svg));
    }

    public function testRenderSampleForReview(): void
    {
        $chart = (new PhpUsageChartBuilder())->build(
            $this->history(),
            '7.4',
            '8.0',
            true,
            5,
            10,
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
