<?php

declare(strict_types=1);

namespace WpPhpFloorMonitor\Chart;

/**
 * Turns any ChartData into an accessible SVG line chart with light and dark colours.
 *
 * Layout adapts to the content: the legend wraps, each line's latest value is
 * labelled in a right-hand gutter (spread apart when labels would overlap), and
 * event labels that would collide stack downwards.
 */
final readonly class SvgRenderer
{
    private const int WIDTH = 800;
    private const int PLOT_HEIGHT = 260;
    private const int MARGIN_LEFT = 48;
    private const int GUTTER = 150;
    private const int MARGIN_RIGHT = 12;
    private const int TITLE_HEIGHT = 30;
    private const int LEGEND_ROW = 20;
    private const int AXIS_HEIGHT = 34;
    private const int FONT = 12;
    private const float CHAR_WIDTH = 6.6;   // rough average glyph width at 12px
    private const int LABEL_GAP = 15;

    public function __construct(private Theme $theme = new Theme()) {}

    public function render(ChartData $chart): string
    {
        $series = $chart->series();
        $thresholds = $chart->thresholds();
        $events = $chart->events();
        $n = count($chart->xLabels);

        // ---- Layout ------------------------------------------------------
        $legendRows = $this->legendLayout($series);
        $legendHeight = max(1, count($legendRows)) * self::LEGEND_ROW;
        $eventRows = $this->eventLayout($events, $n);
        $eventHeight = $eventRows === [] ? 0 : (max(array_column($eventRows, 'row')) + 1) * 16 + 4;

        $plotLeft = self::MARGIN_LEFT;
        $plotRight = self::WIDTH - self::GUTTER - self::MARGIN_RIGHT;
        $plotTop = self::TITLE_HEIGHT + $legendHeight + 8 + $eventHeight;
        $plotBottom = $plotTop + self::PLOT_HEIGHT;
        $height = $plotBottom + self::AXIS_HEIGHT;

        $max = 0.0;
        foreach ($series as $s) {
            foreach ($s->values as $v) {
                if ($v !== null) {
                    $max = max($max, $v);
                }
            }
        }
        foreach ($thresholds as $t) {
            $max = max($max, $t->value);
        }
        $yMax = $this->niceMax($max * 1.1);
        $x = fn(int $i): float => $n <= 1 ? ($plotLeft + $plotRight) / 2 : $plotLeft + ($plotRight - $plotLeft) * $i / ($n - 1);
        $y = fn(float $v): float => $plotBottom - ($plotBottom - $plotTop) * $v / $yMax;

        // ---- Styles ------------------------------------------------------
        $css = $this->css($series);

        $o = [];
        $o[] = sprintf(
            '<svg xmlns="http://www.w3.org/2000/svg" width="%d" height="%d" viewBox="0 0 %d %d" role="img" aria-labelledby="chart-title chart-desc" font-family="-apple-system, BlinkMacSystemFont, \'Segoe UI\', Helvetica, Arial, sans-serif" font-size="%d">',
            self::WIDTH,
            $height,
            self::WIDTH,
            $height,
            self::FONT,
        );
        $o[] = '<title id="chart-title">' . $this->e($chart->title) . '</title>';
        $o[] = '<desc id="chart-desc">' . $this->e($chart->describe()) . '</desc>';
        $o[] = "<style>{$css}</style>";
        $o[] = sprintf('<rect class="surface" x="0" y="0" width="%d" height="%d"/>', self::WIDTH, $height);
        $o[] = sprintf('<text class="text title" x="%d" y="20" font-size="15" font-weight="600">%s</text>', $plotLeft, $this->e($chart->title));

        // Legend
        foreach ($legendRows as $r => $items) {
            $ly = self::TITLE_HEIGHT + $r * self::LEGEND_ROW + 10;
            foreach ($items as [$s, $lx]) {
                $o[] = sprintf('<line class="s-%1$s" x1="%2$.1f" y1="%3$.1f" x2="%4$.1f" y2="%3$.1f" stroke-width="3"/>', $this->cls($s->id), $lx, $ly, $lx + 18);
                $o[] = sprintf('<text class="text" x="%.1f" y="%.1f">%s</text>', $lx + 24, $ly + 4, $this->e($s->label));
            }
        }

        // Grid and y axis
        foreach ($this->ticks($yMax) as $tick) {
            $ty = $y($tick);
            $o[] = sprintf('<line class="grid" x1="%d" y1="%.1f" x2="%d" y2="%.1f"/>', $plotLeft, $ty, $plotRight, $ty);
            $o[] = sprintf('<text class="muted" x="%d" y="%.1f" text-anchor="end">%s%s</text>', $plotLeft - 6, $ty + 4, ChartData::num($tick), $this->e($chart->unit));
        }

        // X axis labels: at most ~8, always including the last.
        if ($n > 0) {
            $step = max(1, (int) ceil($n / 8));
            $shown = [];
            for ($i = $n - 1; $i >= 0; $i -= $step) {
                $shown[] = $i;
            }
            foreach ($shown as $i) {
                $o[] = sprintf('<text class="muted" x="%.1f" y="%.1f" text-anchor="middle">%s</text>', $x($i), $plotBottom + 18, $this->e($chart->xLabels[$i]));
            }
        }

        // Threshold reference lines
        foreach ($thresholds as $t) {
            $ty = $y($t->value);
            $o[] = sprintf('<line class="ref" x1="%d" y1="%.1f" x2="%d" y2="%.1f" stroke-dasharray="6 4"/>', $plotLeft, $ty, $plotRight, $ty);
            $o[] = sprintf('<text class="muted halo" x="%d" y="%.1f">%s (%s%s)</text>', $plotLeft + 6, $ty - 5, $this->e($t->label), ChartData::num($t->value), $this->e($chart->unit));
        }

        // Event markers
        foreach ($eventRows as $er) {
            $e = $er['event'];
            $ex = $x($e->index);
            $dash = $e->style === Event::DOTTED ? ' stroke-dasharray="2 3"' : '';
            $labelY = self::TITLE_HEIGHT + $legendHeight + 8 + $er['row'] * 16 + 12;
            $o[] = sprintf('<line class="event" x1="%.1f" y1="%.1f" x2="%.1f" y2="%d"%s/>', $ex, $labelY + 4, $ex, $plotBottom, $dash);
            $o[] = sprintf('<text class="muted halo" x="%.1f" y="%.1f" text-anchor="%s">%s</text>', $er['x'], $labelY, $er['anchor'], $this->e($e->label));
        }

        // Lines, with gaps for missing weeks
        foreach ($series as $s) {
            $runs = [[]];
            foreach ($s->values as $i => $v) {
                if ($v === null) {
                    $runs[] = [];
                } else {
                    $runs[array_key_last($runs)][] = [$x($i), $y($v)];
                }
            }
            $d = '';
            foreach ($runs as $run) {
                if (count($run) === 1) {
                    $o[] = sprintf('<circle class="dot-%s" cx="%.1f" cy="%.1f" r="3"/>', $this->cls($s->id), $run[0][0], $run[0][1]);
                } elseif (count($run) > 1) {
                    $d .= 'M' . implode('L', array_map(fn(array $p): string => sprintf('%.1f,%.1f', $p[0], $p[1]), $run));
                }
            }
            if ($d !== '') {
                $o[] = sprintf('<path class="s-%s" d="%s" fill="none" stroke-width="2.5" stroke-linejoin="round" stroke-linecap="round"/>', $this->cls($s->id), $d);
            }
        }

        // Direct labels in the right gutter, spread apart so they don't overlap.
        $labels = [];
        foreach ($series as $s) {
            $latest = $s->latest();
            if ($latest !== null) {
                $labels[] = ['s' => $s, 'value' => $latest['value'], 'y' => $y($latest['value']) + 4];
            }
        }
        usort($labels, fn(array $a, array $b): int => $a['y'] <=> $b['y']);
        $ys = self::spread(array_column($labels, 'y'), $plotTop + 4, $plotBottom + 4);
        foreach ($labels as $i => $l) {
            $o[] = sprintf(
                '<text class="t-%s halo" x="%d" y="%.1f" font-weight="600">%s%s %s</text>',
                $this->cls($l['s']->id),
                $plotRight + 8,
                $ys[$i],
                ChartData::num($l['value']),
                $this->e($chart->unit),
                $this->e($this->short($l['s']->label)),
            );
        }

        $o[] = '</svg>';
        return implode("\n", $o) . "\n";
    }

    /**
     * @param list<Series> $series
     * @return list<list<array{0: Series, 1: float}>> rows of [series, x]
     */
    private function legendLayout(array $series): array
    {
        $rows = [];
        $row = [];
        $xPos = (float) self::MARGIN_LEFT;
        $limit = self::WIDTH - self::MARGIN_RIGHT;
        foreach ($series as $s) {
            $w = 24 + strlen($s->label) * self::CHAR_WIDTH + 20;
            if ($row !== [] && $xPos + $w > $limit) {
                $rows[] = $row;
                $row = [];
                $xPos = (float) self::MARGIN_LEFT;
            }
            $row[] = [$s, $xPos];
            $xPos += $w;
        }
        if ($row !== []) {
            $rows[] = $row;
        }
        return $rows;
    }

    /**
     * Stack event labels downwards when they would collide.
     *
     * @param list<Event> $events
     * @return list<array{event: Event, row: int, x: float, anchor: string}>
     */
    private function eventLayout(array $events, int $n): array
    {
        $plotLeft = self::MARGIN_LEFT;
        $plotRight = self::WIDTH - self::GUTTER - self::MARGIN_RIGHT;
        $occupied = []; // row => list of [from, to]
        $out = [];
        usort($events, fn(Event $a, Event $b): int => $a->index <=> $b->index);
        foreach ($events as $e) {
            $ex = $n <= 1 ? ($plotLeft + $plotRight) / 2 : $plotLeft + ($plotRight - $plotLeft) * $e->index / ($n - 1);
            $w = strlen($e->label) * self::CHAR_WIDTH;
            // Anchor so the label stays inside the plot.
            if ($ex + $w + 4 > $plotRight + self::GUTTER) {
                $anchor = 'end';
                $from = $ex - $w - 4;
                $to = $ex;
                $tx = $ex - 4;
            } else {
                $anchor = 'start';
                $from = $ex;
                $to = $ex + $w + 4;
                $tx = $ex + 4;
            }
            $row = 0;
            while (true) {
                $clash = false;
                foreach ($occupied[$row] ?? [] as [$a, $b]) {
                    if ($from < $b + 6 && $to > $a - 6) {
                        $clash = true;
                        break;
                    }
                }
                if (!$clash) {
                    break;
                }
                $row++;
            }
            $occupied[$row][] = [$from, $to];
            $out[] = ['event' => $e, 'row' => $row, 'x' => $tx, 'anchor' => $anchor];
        }
        return $out;
    }

    /**
     * Push label positions apart so none are closer than LABEL_GAP, staying within [$min, $max].
     *
     * @param list<float> $ys
     * @return list<float> the adjusted positions, in ascending order
     */
    public static function spread(array $ys, float $min, float $max): array
    {
        sort($ys);
        $count = count($ys);
        for ($i = 1; $i < $count; $i++) {
            if ($ys[$i] - $ys[$i - 1] < self::LABEL_GAP) {
                $ys[$i] = $ys[$i - 1] + self::LABEL_GAP;
            }
        }
        // If pushed past the bottom, shift the stack back up.
        if ($count > 0 && $ys[$count - 1] > $max) {
            $ys[$count - 1] = $max;
            for ($i = $count - 2; $i >= 0; $i--) {
                if ($ys[$i + 1] - $ys[$i] < self::LABEL_GAP) {
                    $ys[$i] = $ys[$i + 1] - self::LABEL_GAP;
                }
            }
        }
        return array_values(array_map(fn(float $y): float => max($min, $y), $ys));
    }

    /** @param list<Series> $series */
    private function css(array $series): string
    {
        [$surface, $surfaceDark] = Theme::SURFACE;
        [$text, $textDark] = Theme::TEXT;
        [$muted, $mutedDark] = Theme::MUTED;
        [$grid, $gridDark] = Theme::GRID;
        [$ref, $refDark] = Theme::REFERENCE;

        $light = ".surface{fill:{$surface}}.text{fill:{$text}}.muted{fill:{$muted}}"
            . ".grid{stroke:{$grid};stroke-width:1}.ref{stroke:{$ref};stroke-width:1.5}.event{stroke:{$muted};stroke-width:1.5}"
            . ".halo{paint-order:stroke;stroke:{$surface};stroke-width:4px;stroke-linejoin:round}";
        $dark = ".surface{fill:{$surfaceDark}}.text{fill:{$textDark}}.muted{fill:{$mutedDark}}"
            . ".grid{stroke:{$gridDark}}.ref{stroke:{$refDark}}.event{stroke:{$mutedDark}}.halo{stroke:{$surfaceDark}}";
        foreach ($series as $s) {
            [$c, $cd] = $this->theme->colour($s->id);
            $k = $this->cls($s->id);
            $light .= ".s-{$k}{stroke:{$c}}.t-{$k}{fill:{$c}}.dot-{$k}{fill:{$c}}";
            $dark .= ".s-{$k}{stroke:{$cd}}.t-{$k}{fill:{$cd}}.dot-{$k}{fill:{$cd}}";
        }
        return $light . "@media (prefers-color-scheme: dark){{$dark}}";
    }

    private function niceMax(float $v): float
    {
        if ($v <= 10) {
            return 10;
        }
        foreach ([20, 25, 30, 40, 50, 60, 80, 100] as $nice) {
            if ($v <= $nice) {
                return $nice;
            }
        }
        return 100;
    }

    /** @return list<float> */
    private function ticks(float $yMax): array
    {
        $step = $yMax <= 10 ? 2 : ($yMax <= 30 ? 5 : ($yMax <= 60 ? 10 : 20));
        $ticks = [];
        for ($t = 0; $t <= $yMax + 0.001; $t += $step) {
            $ticks[] = (float) $t;
        }
        return $ticks;
    }

    /** "PHP 7.4 or older" → "7.4 or older" for the gutter. */
    private function short(string $label): string
    {
        return (string) preg_replace('/^PHP\s+/', '', $label);
    }

    private function cls(string $id): string
    {
        return (string) preg_replace('/[^a-z0-9_-]/i', '-', $id);
    }

    private function e(string $s): string
    {
        return htmlspecialchars($s, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }
}
