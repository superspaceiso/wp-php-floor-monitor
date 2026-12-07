<?php

declare(strict_types=1);

namespace WpPhpFloorMonitor\Chart;

/**
 * Fixed colour per series id, so a line keeps its colour when others are
 * added or removed. Plain colours only (no CSS variables), with a dark override.
 */
final class Theme
{
    /** id => [light, dark] */
    private const array SLOTS = [
        'floor' => ['#2563eb', '#60a5fa'],    // blue
        'next' => ['#d9480f', '#fb923c'],     // orange
        'ceiling' => ['#0e7490', '#22d3ee'],  // aqua
    ];

    public const array SURFACE = ['#ffffff', '#0d1117'];
    public const array TEXT = ['#1f2328', '#e6edf3'];
    public const array MUTED = ['#59636e', '#9198a1'];
    public const array GRID = ['#d1d9e0', '#30363d'];
    public const array REFERENCE = ['#8c959f', '#6e7681'];

    /** @return array{0: string, 1: string} [light, dark] */
    public function colour(string $seriesId): array
    {
        return self::SLOTS[$seriesId] ?? self::TEXT;
    }
}
