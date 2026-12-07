<?php

declare(strict_types=1);

namespace WpPhpFloorMonitor;

/**
 * The weekly states for the floor and (optionally) the ceiling.
 *
 * Pure functions: the week counts come from History::streak(), so these only
 * map a share and a count to a state.
 */
final class Rules
{
    public const string WATCHING = 'watching';
    public const string APPROACHING = 'approaching';
    public const string READY = 'ready';
    public const string CORE_DROPPED = 'core_dropped';
    public const string INVALID = 'invalid';

    public const string CEILING_NONE = 'none';
    public const string CEILING_EMERGING = 'ceiling_emerging';
    public const string CEILING_ADOPTED = 'ceiling_adopted';

    public const array LABELS = [
        self::WATCHING => 'Watching',
        self::APPROACHING => 'Approaching',
        self::READY => 'Ready',
        self::CORE_DROPPED => 'Core dropped',
        self::INVALID => 'No data',
        self::CEILING_NONE => 'Not yet seen',
        self::CEILING_EMERGING => 'Emerging',
        self::CEILING_ADOPTED => 'Adopted',
    ];

    /**
     * @param ?float $share      share on the floor or older, null when there is no valid reading
     * @param ?string $coreMin   core's minimum PHP, null when unknown this week
     * @param int $weeksBelow    consecutive weeks below ready_below_percent, including this one
     */
    public static function floorState(?float $share, ?string $coreMin, string $floor, int $weeksBelow, float $warnBelow, int $consecutiveWeeks): string
    {
        if ($coreMin !== null && Version::compare($coreMin, $floor) > 0) {
            return self::CORE_DROPPED;
        }
        if ($share === null) {
            return self::INVALID;
        }
        if ($weeksBelow >= $consecutiveWeeks) {
            return self::READY;
        }
        if ($share < $warnBelow) {
            return self::APPROACHING;
        }
        return self::WATCHING;
    }

    /**
     * @param ?float $share   share on the ceiling or newer, null when there is no valid reading
     * @param int $weeksAbove consecutive weeks at or above ready_above_percent, including this one
     * @param array{version: string, notice_above_percent: int|float, ready_above_percent: int|float, consecutive_weeks: int} $ceiling
     */
    public static function ceilingState(?float $share, int $weeksAbove, array $ceiling): string
    {
        if ($share === null) {
            return self::INVALID;
        }
        if ($weeksAbove >= $ceiling['consecutive_weeks']) {
            return self::CEILING_ADOPTED;
        }
        if ($share >= (float) $ceiling['notice_above_percent']) {
            return self::CEILING_EMERGING;
        }
        return self::CEILING_NONE;
    }
}
