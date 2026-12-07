<?php

declare(strict_types=1);

namespace WpPhpFloorMonitor\Chart;

/** A horizontal reference line, e.g. "7.4 ready" at 5%. */
final readonly class Threshold
{
    public function __construct(
        public float $value,
        public string $label,
    ) {}
}
