<?php

declare(strict_types=1);

namespace WpPhpFloorMonitor\Chart;

/** One line on the chart. A null value is a gap (no valid data); gaps are never interpolated. */
final readonly class Series
{
    /** @param list<?float> $values one per x position */
    public function __construct(
        public string $id,
        public string $label,
        public array $values,
    ) {}

    /** @return array{index: int, value: float}|null */
    public function latest(): ?array
    {
        for ($i = count($this->values) - 1; $i >= 0; $i--) {
            if ($this->values[$i] !== null) {
                return ['index' => $i, 'value' => $this->values[$i]];
            }
        }
        return null;
    }
}
