<?php

declare(strict_types=1);

namespace WpPhpFloorMonitor;

/**
 * The usage chart as a Mermaid xychart, embedded in the tracking issue body.
 *
 * GitHub renders it in the issue itself, so there's no image to publish and it
 * works in private repositories. Mermaid line charts can't show gaps or a
 * legend, so weeks with no data are left out and a key follows the chart.
 */
final class MermaidChart
{
    public const int MAX_WEEKS = 52;

    /** Up to this many weeks every week is labelled; beyond it only months are. */
    private const int ALL_LABELS_UP_TO = 13;

    /** Zero-width space: an invisible label Mermaid does not trim. */
    private const string BLANK = "\u{200B}";

    /** Line colours, in the order the lines are added; thresholds are grey. */
    private const array COLOURS = ['floor' => '#2563eb', 'next' => '#d9480f', 'ceiling' => '#0e7490'];
    private const array COLOUR_NAMES = ['floor' => 'Blue', 'next' => 'orange', 'ceiling' => 'teal'];
    private const string THRESHOLD_COLOUR = '#8c959f';

    /**
     * @param array{version: string, notice_above_percent: int|float, ready_above_percent: int|float}|null $ceiling
     * @return ?string markdown (the mermaid block and its key), or null when there's no data yet
     */
    public static function render(
        History $history,
        string $floor,
        ?string $next,
        bool $showNext,
        float $readyBelow,
        float $warnBelow,
        ?array $ceiling = null,
    ): ?string {
        $entries = array_values(array_filter($history->entries(), fn(array $e): bool => $e['dist'] !== null));
        $entries = array_slice($entries, -self::MAX_WEEKS);
        if ($entries === []) {
            return null;
        }

        // id => [label, share of sites for one week's distribution]
        $lines = ['floor' => ["PHP {$floor} or older", fn(array $d): float => Usage::shareAtOrBelow($d, $floor)]];
        if ($showNext && $next !== null) {
            $lines['next'] = ["PHP {$next} or older", fn(array $d): float => Usage::shareAtOrBelow($d, $next)];
        }
        if ($ceiling !== null) {
            $version = $ceiling['version'];
            $lines['ceiling'] = ["PHP {$version} or newer", fn(array $d): float => Usage::shareAtOrAbove($d, $version)];
        }
        /** @var array<string, array{label: string, values: list<float>}> $series */
        $series = [];
        foreach ($lines as $id => [$label, $share]) {
            $series[$id] = [
                'label' => $label,
                'values' => array_map(fn(array $e): float => round($share($e['dist']), 1), $entries),
            ];
        }

        // Reference lines, one per distinct value.
        $thresholds = [];
        foreach ([[$readyBelow, "{$floor} ready"], [$warnBelow, "{$floor} approaching"]] as [$value, $label]) {
            $thresholds[Markdown::num($value)][] = $label;
        }
        if ($ceiling !== null) {
            $thresholds[Markdown::num((float) $ceiling['ready_above_percent'])][] = "{$ceiling['version']} adopted";
        }
        ksort($thresholds, SORT_NUMERIC);

        $max = 0.0;
        foreach ($series as $s) {
            $max = max($max, ...$s['values']);
        }
        $max = max($max, ...array_map(floatval(...), array_keys($thresholds)));

        $palette = [];
        foreach (array_keys($series) as $id) {
            $palette[] = self::COLOURS[$id];
        }
        foreach ($thresholds as $_) {
            $palette[] = self::THRESHOLD_COLOUR;
        }

        $out = [];
        $out[] = '```mermaid';
        $out[] = '%%{init: {"themeVariables": {"xyChart": {"plotColorPalette": "' . implode(', ', $palette) . '"}}}}%%';
        $out[] = 'xychart-beta';
        $out[] = '    title "PHP versions on WordPress sites (%)"';
        $out[] = '    x-axis [' . implode(', ', array_map(fn(string $l): string => "\"{$l}\"", self::labels(array_column($entries, 'week')))) . ']';
        $out[] = '    y-axis "% of sites" 0 --> ' . self::niceMax($max * 1.1);
        foreach ($series as $s) {
            $out[] = '    line [' . implode(', ', array_map(Markdown::num(...), $s['values'])) . ']';
        }
        foreach (array_keys($thresholds) as $value) {
            $out[] = '    line [' . implode(', ', array_fill(0, count($entries), (string) $value)) . ']';
        }
        $out[] = '```';
        $out[] = '';

        $key = [];
        foreach ($series as $id => $s) {
            $key[] = self::COLOUR_NAMES[$id] . ": {$s['label']}";
        }
        $key[] = 'grey: ' . implode(', ', array_map(
            fn(string $value, array $labels): string => "{$value}% (" . implode(', ', $labels) . ')',
            array_keys($thresholds),
            $thresholds,
        ));
        $out[] = '<sub>' . implode(' · ', $key) . '. Weeks with no data are left out.</sub>';

        $changes = self::changes($entries);
        if ($changes !== []) {
            $out[] = '';
            $out[] = '<sub>' . implode(' · ', $changes) . '</sub>';
        }
        return implode("\n", $out);
    }

    /**
     * Weeks where the project's floor or core's minimum changed, within the chart.
     *
     * @param list<array<string, mixed>> $entries
     * @return list<string>
     */
    private static function changes(array $entries): array
    {
        $out = [];
        foreach (['floor' => 'Floor', 'core_min' => 'Core minimum'] as $field => $name) {
            $prev = null;
            foreach ($entries as $e) {
                $v = $e[$field] ?? null;
                if ($v === null) {
                    continue;
                }
                if ($prev !== null && Version::compare($v, $prev) !== 0) {
                    $out[] = "{$name} {$prev} → {$v} in the week of {$e['week']}";
                }
                $prev = $v;
            }
        }
        return $out;
    }

    /**
     * X-axis labels. Mermaid prints every label, so beyond a few weeks only the
     * first week of each month is named; the rest get zero-width spaces, a
     * different number each, because Mermaid trims whitespace and merges
     * categories with the same label.
     *
     * @param list<string> $weeks
     * @return list<string>
     */
    private static function labels(array $weeks): array
    {
        if (count($weeks) <= self::ALL_LABELS_UP_TO) {
            return array_map(fn(string $w): string => substr($w, 2), $weeks);
        }
        // A month is named on its first week in the chart, except a month the
        // chart starts part-way through. The year goes on the first name and
        // on each January.
        $out = [];
        $lastMonth = null;
        $named = false;
        foreach ($weeks as $i => $week) {
            $date = new \DateTimeImmutable($week);
            $month = $date->format('Y-m');
            $newMonth = $lastMonth === null ? (int) $date->format('j') <= 7 : $month !== $lastMonth;
            $lastMonth = $month;
            if (!$newMonth) {
                $out[] = str_repeat(self::BLANK, $i + 1);
                continue;
            }
            $out[] = $date->format(!$named || $date->format('n') === '1' ? 'M y' : 'M');
            $named = true;
        }
        return $out;
    }

    private static function niceMax(float $v): int
    {
        foreach ([10, 20, 25, 30, 40, 50, 60, 80, 100] as $nice) {
            if ($v <= $nice) {
                return $nice;
            }
        }
        return 100;
    }
}
