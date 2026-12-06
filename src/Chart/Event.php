<?php

declare(strict_types=1);

namespace WpPhpFloorMonitor\Chart;

/** A vertical marker at an x position, e.g. a floor change or "Ticket #12 opened". */
final class Event
{
    public const SOLID = 'solid';
    public const DOTTED = 'dotted';

    public function __construct(
        public readonly int $index,
        public readonly string $label,
        public readonly string $style = self::SOLID,
    ) {
        if (!in_array($style, [self::SOLID, self::DOTTED], true)) {
            throw new \InvalidArgumentException("Unknown event style: {$style}");
        }
    }
}
