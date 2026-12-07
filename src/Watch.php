<?php

declare(strict_types=1);

namespace WpPhpFloorMonitor;

/**
 * One watched PHP version: the share of sites on one side of it, compared with
 * a threshold for a number of weeks.
 *
 * The floor and the ceiling are both watches. The floor watches "this version
 * and older" falling below its thresholds; the ceiling watches "this version
 * and newer" rising to them. Everything else (states, week counts, trigger
 * sentences, ticket keys) works the same way for both.
 */
final class Watch
{
    public const string FLOOR = 'floor';
    public const string CEILING = 'ceiling';

    /**
     * @param string $id         "floor" or "ceiling"; also the scope of its tickets
     * @param bool $older        true: watch this version and older falling; false: this version and newer rising
     * @param float $ready       the threshold a week has to pass to count towards ready
     * @param float $warn        the early-warning threshold
     * @param int $weeks         weeks in a row past $ready before the state is ready
     * @param array{quiet: string, warn: string, ready: string} $states the state names, as tickets' "when" uses them
     * @param string $warnName   what the early-warning threshold is called in sentences
     */
    private function __construct(
        public readonly string $id,
        public readonly string $version,
        public readonly bool $older,
        public readonly float $ready,
        public readonly float $warn,
        public readonly int $weeks,
        public readonly array $states,
        public readonly string $warnName,
    ) {}

    public static function floor(string $version, Config $config): self
    {
        return new self(
            self::FLOOR,
            $version,
            true,
            $config->readyBelow,
            $config->warnBelow,
            $config->consecutiveWeeks,
            ['quiet' => Rules::WATCHING, 'warn' => Rules::APPROACHING, 'ready' => Rules::READY],
            'warning',
        );
    }

    /** @param array{version: string, notice_above_percent: int|float, ready_above_percent: int|float, consecutive_weeks: int} $ceiling */
    public static function ceiling(array $ceiling): self
    {
        return new self(
            self::CEILING,
            $ceiling['version'],
            false,
            (float) $ceiling['ready_above_percent'],
            (float) $ceiling['notice_above_percent'],
            $ceiling['consecutive_weeks'],
            ['quiet' => Rules::CEILING_NONE, 'warn' => Rules::CEILING_EMERGING, 'ready' => Rules::CEILING_ADOPTED],
            'notice',
        );
    }

    /** "older" or "newer", as in "PHP 7.4 and older". */
    public function side(): string
    {
        return $this->older ? 'older' : 'newer';
    }

    /** @param array<string, float> $dist */
    public function share(array $dist): float
    {
        return $this->older ? Usage::shareAtOrBelow($dist, $this->version) : Usage::shareAtOrAbove($dist, $this->version);
    }

    /** Whether a share is past $threshold in this watch's direction. */
    public function past(float $share, float $threshold): bool
    {
        return $this->older ? $share < $threshold : $share >= $threshold;
    }

    /**
     * Whether a week's distribution counts towards ready.
     *
     * @param array<string, float> $dist
     */
    public function counts(array $dist): bool
    {
        return $this->past($this->share($dist), $this->ready);
    }

    /**
     * @param ?float $share   this week's share, null when there is no valid reading
     * @param int $weeksPast  weeks in a row past the ready threshold, including this one
     * @param ?string $coreMin core's minimum PHP, null when unknown; only the floor uses it
     */
    public function state(?float $share, int $weeksPast, ?string $coreMin): string
    {
        if ($this->older && $coreMin !== null && Version::compare($coreMin, $this->version) > 0) {
            return Rules::CORE_DROPPED;
        }
        if ($share === null) {
            return Rules::INVALID;
        }
        if ($weeksPast >= $this->weeks) {
            return $this->states['ready'];
        }
        if ($this->past($share, $this->warn)) {
            return $this->states['warn'];
        }
        return $this->states['quiet'];
    }

    /**
     * The {{trigger}} sentence.
     *
     * @param list<float> $recentShares valid shares, oldest first, ending with this week
     */
    public function trigger(string $state, ?float $share, int $weeksPast, array $recentShares, ?string $coreMin): string
    {
        $pct = fn(float $v): string => Markdown::percent($v) . '%';
        $php = "PHP {$this->version} and {$this->side()}";
        return match ($state) {
            Rules::CORE_DROPPED => "WordPress core now requires PHP {$coreMin}, above this project's floor of PHP {$this->version}.",
            $this->states['ready'] => sprintf(
                '%s has been %s %s%% for %d consecutive week%s (%s).',
                $php,
                $this->older ? 'below' : 'at or above',
                Markdown::num($this->ready),
                $weeksPast,
                $weeksPast === 1 ? '' : 's',
                implode(', ', array_map($pct, array_slice($recentShares, -$weeksPast))),
            ),
            $this->states['warn'] => sprintf(
                '%s %s %s of WordPress sites, %s the %s%% %s threshold.',
                $php,
                $this->older ? 'is down to' : 'has reached',
                $pct((float) $share),
                $this->older ? 'under' : 'past',
                Markdown::num($this->warn),
                $this->warnName,
            ),
            $this->states['quiet'] => sprintf('%s is on %s of WordPress sites.', $php, $pct((float) $share)),
            default => 'No valid PHP usage data this week.',
        };
    }

    /** The part of a ticket key after "@": the floor version, or "ceiling-<version>". */
    public function ticketScope(): string
    {
        return $this->older ? $this->version : 'ceiling-' . $this->version;
    }
}
