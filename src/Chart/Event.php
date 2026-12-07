<?php

declare(strict_types=1);

namespace WpPhpFloorMonitor\Chart;

/** A vertical marker at an x position, e.g. a floor change or "Ticket #12 opened". */
final readonly class Event
{
    public const string SOLID = 'solid';
    public const string DOTTED = 'dotted';

    public function __construct(
        public int $index,
        public string $label,
        public string $style = self::SOLID,
    ) {
        if (!in_array($style, [self::SOLID, self::DOTTED], true)) {
            throw new \InvalidArgumentException("Unknown event style: {$style}");
        }
    }
}
