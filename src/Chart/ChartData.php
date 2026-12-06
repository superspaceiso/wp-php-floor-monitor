<?php

declare(strict_types=1);

namespace WpPhpFloorMonitor\Chart;

/**
 * A generic line chart: lines, reference lines and markers. Knows nothing about PHP.
 */
final class ChartData
{
    public const MAX_SERIES = 4;

    /** @var list<Series> */
    private array $series = [];
    /** @var list<Threshold> */
    private array $thresholds = [];
    /** @var list<Event> */
    private array $events = [];

    /**
     * @param list<string> $xLabels one label per x position
     */
    public function __construct(
        public readonly string $title,
        public readonly array $xLabels,
        public readonly string $unit = '%',
    ) {
    }

    public function addSeries(Series $series): self
    {
        if (count($this->series) >= self::MAX_SERIES) {
            throw new \LengthException('A chart holds at most ' . self::MAX_SERIES . ' lines; split it into two charts');
        }
        if (count($series->values) !== count($this->xLabels)) {
            throw new \InvalidArgumentException("Series {$series->id} has " . count($series->values) . ' values for ' . count($this->xLabels) . ' x positions');
        }
        foreach ($this->series as $existing) {
            if ($existing->id === $series->id) {
                throw new \InvalidArgumentException("Duplicate series id: {$series->id}");
            }
        }
        $this->series[] = $series;
        return $this;
    }

    public function addThreshold(Threshold $threshold): self
    {
        $this->thresholds[] = $threshold;
        return $this;
    }

    public function addEvent(Event $event): self
    {
        if ($event->index < 0 || $event->index >= count($this->xLabels)) {
            throw new \OutOfRangeException("Event \"{$event->label}\" is outside the chart");
        }
        $this->events[] = $event;
        return $this;
    }

    /** @return list<Series> */
    public function series(): array
    {
        return $this->series;
    }

    /**
     * Thresholds with the same value merged into one line with one label.
     *
     * @return list<Threshold>
     */
    public function thresholds(): array
    {
        $byValue = [];
        foreach ($this->thresholds as $t) {
            $key = number_format($t->value, 4, '.', '');
            $byValue[$key][] = $t->label;
        }
        ksort($byValue, SORT_NUMERIC);
        $out = [];
        foreach ($byValue as $value => $labels) {
            $out[] = new Threshold((float) $value, implode(' · ', array_values(array_unique($labels))));
        }
        return $out;
    }

    /** @return list<Event> */
    public function events(): array
    {
        return $this->events;
    }

    /** Text description generated from the data, for <desc> and screen readers. */
    public function describe(): string
    {
        $parts = [];
        $n = count($this->xLabels);
        if ($n > 0) {
            $parts[] = "{$n} weeks from {$this->xLabels[0]} to {$this->xLabels[$n - 1]}.";
        }
        foreach ($this->series as $s) {
            $latest = $s->latest();
            $parts[] = $latest === null
                ? "{$s->label}: no data."
                : sprintf('%s: %s%s in the week of %s.', $s->label, self::num($latest['value']), $this->unit, $this->xLabels[$latest['index']]);
        }
        foreach ($this->thresholds() as $t) {
            $parts[] = sprintf('Threshold %s at %s%s.', $t->label, self::num($t->value), $this->unit);
        }
        foreach ($this->events as $e) {
            $parts[] = "{$e->label} in the week of {$this->xLabels[$e->index]}.";
        }
        return implode(' ', $parts);
    }

    public static function num(float $v): string
    {
        return rtrim(rtrim(number_format($v, 1, '.', ''), '0'), '.');
    }
}
