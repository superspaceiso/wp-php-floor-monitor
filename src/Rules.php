<?php

declare(strict_types=1);

namespace WpPhpFloorMonitor;

/**
 * The weekly state machine for the floor and (optionally) the ceiling.
 *
 * Counts are keyed by ISO week: a rerun in the same week re-evaluates the
 * state from the latest reading but can't count the week twice. Invalid weeks
 * neither advance nor reset a count.
 */
final class Rules
{
    public const WATCHING = 'watching';
    public const APPROACHING = 'approaching';
    public const READY = 'ready';
    public const CORE_DROPPED = 'core_dropped';
    public const INVALID = 'invalid';

    public const CEILING_NONE = 'none';
    public const CEILING_EMERGING = 'ceiling_emerging';
    public const CEILING_ADOPTED = 'ceiling_adopted';

    public const LABELS = [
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
     * Move the state to a new floor: the count starts again from zero.
     */
    public static function setFloor(RunState $state, string $floor): void
    {
        if ($state->floor !== $floor) {
            $state->floor = $floor;
            $state->consecutive = 0;
            $state->countBase = 0;
            $state->countWeek = null;
        }
    }

    /**
     * Apply this week's reading to the floor count and return the floor state.
     *
     * @param ?float $share share on the floor or older, null when the PHP stats were invalid
     * @param ?string $coreMin core's minimum PHP, null when unknown this week
     */
    public static function evaluateFloor(
        RunState $state,
        string $week,
        ?float $share,
        ?string $coreMin,
        string $floor,
        float $readyBelow,
        float $warnBelow,
        int $consecutiveWeeks,
    ): string {
        if ($share === null) {
            if ($state->invalidWeek !== $week) {
                $state->invalidStreak++;
                $state->invalidWeek = $week;
            }
        } else {
            $state->invalidStreak = 0;
            $state->invalidWeek = null;
            [$state->consecutive, $state->countBase, $state->countWeek] =
                self::count($state->consecutive, $state->countBase, $state->countWeek, $week, $share < $readyBelow);
        }

        if ($coreMin !== null && Version::compare($coreMin, $floor) > 0) {
            return self::CORE_DROPPED;
        }
        if ($share === null) {
            return self::INVALID;
        }
        if ($state->consecutive >= $consecutiveWeeks) {
            return self::READY;
        }
        if ($share < $warnBelow) {
            return self::APPROACHING;
        }
        return self::WATCHING;
    }

    /**
     * Apply this week's reading to the ceiling count and return the ceiling state.
     *
     * @param ?float $share share on the ceiling or newer, null when invalid
     * @param array{version: string, notice_above_percent: int|float, ready_above_percent: int|float, consecutive_weeks: int} $ceiling
     */
    public static function evaluateCeiling(RunState $state, string $week, ?float $share, array $ceiling): string
    {
        if ($state->ceiling['version'] !== $ceiling['version']) {
            $state->ceiling = ['version' => $ceiling['version'], 'consecutive' => 0, 'count_week' => null, 'count_base' => 0];
        }
        if ($share === null) {
            return self::INVALID;
        }
        $c = &$state->ceiling;
        [$c['consecutive'], $c['count_base'], $c['count_week']] =
            self::count($c['consecutive'], $c['count_base'], $c['count_week'], $week, $share >= (float) $ceiling['ready_above_percent']);
        unset($c);

        if ($state->ceiling['consecutive'] >= $ceiling['consecutive_weeks']) {
            return self::CEILING_ADOPTED;
        }
        if ($share >= (float) $ceiling['notice_above_percent']) {
            return self::CEILING_EMERGING;
        }
        return self::CEILING_NONE;
    }

    /**
     * Advance or reset a consecutive-weeks count, at most once per week.
     *
     * @return array{0: int, 1: int, 2: string} [count, base, week]
     */
    private static function count(int $count, int $base, ?string $countWeek, string $week, bool $met): array
    {
        if ($countWeek !== $week) {
            // A new week: what we had becomes the base for this week.
            $base = $count;
        }
        return [$met ? $base + 1 : 0, $base, $week];
    }

    /** True when the run has failed to get valid data often enough to alert maintainers. */
    public static function shouldAlert(RunState $state, int $limit = 3): bool
    {
        return $state->invalidStreak >= $limit;
    }
}
