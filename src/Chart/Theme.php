<?php

declare(strict_types=1);

namespace WpPhpFloorMonitor\Chart;

/**
 * Fixed colour slot per series id, so a line keeps its colour when others are
 * added or removed. Plain colours only (no CSS variables), with a dark override.
 */
final class Theme
{
    /** id => [light, dark] */
    private const SLOTS = [
        'floor' => ['#2563eb', '#60a5fa'],    // blue
        'next' => ['#d9480f', '#fb923c'],     // orange
        'ceiling' => ['#0e7490', '#22d3ee'],  // aqua
    ];

    /** For any other id, in order of first use. */
    private const SPARE = [
        ['#7c3aed', '#c4b5fd'],               // violet
        ['#4d7c0f', '#a3e635'],               // green
    ];

    public const SURFACE = ['#ffffff', '#0d1117'];
    public const TEXT = ['#1f2328', '#e6edf3'];
    public const MUTED = ['#59636e', '#9198a1'];
    public const GRID = ['#d1d9e0', '#30363d'];
    public const REFERENCE = ['#8c959f', '#6e7681'];

    /** @var array<string, array{0: string, 1: string}> */
    private array $assigned = [];

    /** @return array{0: string, 1: string} [light, dark] */
    public function colour(string $seriesId): array
    {
        if (isset(self::SLOTS[$seriesId])) {
            return self::SLOTS[$seriesId];
        }
        if (!isset($this->assigned[$seriesId])) {
            $this->assigned[$seriesId] = self::SPARE[count($this->assigned) % count(self::SPARE)];
        }
        return $this->assigned[$seriesId];
    }
}
