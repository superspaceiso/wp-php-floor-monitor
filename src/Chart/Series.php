<?php

declare(strict_types=1);

namespace WpPhpFloorMonitor\Chart;

/** One line on the chart. A null value is a gap (no valid data); gaps are never interpolated. */
final class Series
{
    /** @param list<?float> $values one per x position */
    public function __construct(
        public readonly string $id,
        public readonly string $label,
        public readonly array $values,
    ) {
    }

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
