<?php

declare(strict_types=1);

namespace WpPhpFloorMonitor\Chart;

use WpPhpFloorMonitor\History;
use WpPhpFloorMonitor\Usage;
use WpPhpFloorMonitor\Version;

/**
 * The one domain-aware part of the chart: builds ChartData from history.json
 * and config. Floors, ceilings and PHP versions live here and nowhere else.
 */
final class PhpUsageChartBuilder
{
    /**
     * @param array{version: string, notice_above_percent: int|float, ready_above_percent: int|float}|null $ceiling
     * @param list<Event> $extraEvents e.g. new Event($i, 'Ticket #12 opened')
     */
    public function build(
        History $history,
        string $floor,
        ?string $next,
        bool $showNext,
        float $readyBelow,
        float $warnBelow,
        ?array $ceiling = null,
        array $extraEvents = [],
    ): ChartData {
        $entries = $history->entries();
        $weeks = array_map(fn(array $e) => $e['week'], $entries);
        $chart = new ChartData("PHP {$floor} usage on WordPress sites", $weeks);

        $chart->addSeries(new Series('floor', "PHP {$floor} or older", $this->shares($entries, fn($d): float => Usage::shareAtOrBelow($d, $floor))));
        if ($showNext && $next !== null) {
            $chart->addSeries(new Series('next', "PHP {$next} or older", $this->shares($entries, fn($d): float => Usage::shareAtOrBelow($d, $next))));
        }
        if ($ceiling !== null) {
            $v = $ceiling['version'];
            $chart->addSeries(new Series('ceiling', "PHP {$v} or newer", $this->shares($entries, fn($d): float => Usage::shareAtOrAbove($d, $v))));
        }

        $chart->addThreshold(new Threshold($readyBelow, "{$floor} ready"));
        $chart->addThreshold(new Threshold($warnBelow, "{$floor} approaching"));
        if ($ceiling !== null) {
            $chart->addThreshold(new Threshold((float) $ceiling['notice_above_percent'], "{$ceiling['version']} emerging"));
            $chart->addThreshold(new Threshold((float) $ceiling['ready_above_percent'], "{$ceiling['version']} adopted"));
        }

        foreach ($this->changes($entries, 'floor') as [$i, $from, $to]) {
            $chart->addEvent(new Event($i, "Floor {$from} → {$to}", Event::SOLID));
        }
        foreach ($this->changes($entries, 'core_min') as [$i, $from, $to]) {
            $chart->addEvent(new Event($i, "Core minimum {$from} → {$to}", Event::DOTTED));
        }
        foreach ($extraEvents as $e) {
            $chart->addEvent($e);
        }
        return $chart;
    }

    /**
     * @param list<array<string, mixed>> $entries
     * @return list<?float>
     */
    private function shares(array $entries, callable $fn): array
    {
        return array_map(fn(array $e): ?float => $e['dist'] === null ? null : round($fn($e['dist']), 2), $entries);
    }

    /**
     * Positions where a recorded version changes, ignoring weeks where it's unknown.
     *
     * @param list<array<string, mixed>> $entries
     * @return list<array{0: int, 1: string, 2: string}>
     */
    private function changes(array $entries, string $field): array
    {
        $out = [];
        $prev = null;
        foreach ($entries as $i => $e) {
            $v = $e[$field] ?? null;
            if ($v === null) {
                continue;
            }
            if ($prev !== null && Version::compare($v, $prev) !== 0) {
                $out[] = [$i, $prev, $v];
            }
            $prev = $v;
        }
        return $out;
    }
}
