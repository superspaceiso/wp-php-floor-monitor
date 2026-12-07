<?php

declare(strict_types=1);

namespace WpPhpFloorMonitor;

/**
 * history.json: one entry per ISO week, oldest first, holding the full PHP
 * version distribution so any floor's share can be recalculated for any week.
 *
 * Entry: {"week": "2026-12-07", "floor": "7.4", "core_min": "7.4",
 *         "dist": {"7.4": 4.6, ...} | null, "fetched_at": "...", "source": "..."}
 *
 * It is the single source of truth for the weekly counts: streak() derives them,
 * so a rerun can never count a week twice.
 */
final class History
{
    /** @param list<array<string, mixed>> $entries */
    private function __construct(private array $entries) {}

    public static function empty(): self
    {
        return new self([]);
    }

    /**
     * Parse history.json. Malformed entries are dropped rather than failing the run,
     * and so is any entry whose week isn't a Monday or is after $latestWeek.
     */
    public static function fromJson(?string $json, ?string $latestWeek = null): self
    {
        if ($json === null || trim($json) === '') {
            return self::empty();
        }
        $data = json_decode($json, true);
        if (!is_array($data) || !array_is_list($data)) {
            return self::empty();
        }
        $entries = [];
        foreach ($data as $entry) {
            $clean = self::clean($entry);
            if ($clean !== null && ($latestWeek === null || $clean['week'] <= $latestWeek)) {
                $entries[$clean['week']] = $clean;
            }
        }
        ksort($entries);
        return new self(array_values($entries));
    }

    /** @return array<string, mixed>|null */
    private static function clean(mixed $entry): ?array
    {
        if (!is_array($entry) || !is_string($entry['week'] ?? null) || !self::isWeekKey($entry['week'])) {
            return null;
        }
        $dist = null;
        if (is_array($entry['dist'] ?? null)) {
            try {
                // Same checks as a live response, so feed data is held to the same standard.
                $dist = Usage::validateStats($entry['dist']);
            } catch (InvalidDataException) {
                $dist = null;
            }
        }
        return [
            'week' => $entry['week'],
            'floor' => Version::isMinor($entry['floor'] ?? null) ? $entry['floor'] : null,
            'core_min' => Version::isMinor($entry['core_min'] ?? null) ? $entry['core_min'] : null,
            'dist' => $dist,
            'fetched_at' => is_string($entry['fetched_at'] ?? null) ? $entry['fetched_at'] : null,
            'source' => is_string($entry['source'] ?? null) ? $entry['source'] : null,
            'state' => is_string($entry['state'] ?? null) && isset(Rules::LABELS[$entry['state']]) ? $entry['state'] : null,
        ];
    }

    /** A real date that is the Monday starting its ISO week. */
    private static function isWeekKey(string $week): bool
    {
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $week)) {
            return false;
        }
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $week, new \DateTimeZone('UTC'));
        return $date !== false && $date->format('Y-m-d') === $week && Week::key($date) === $week;
    }

    /**
     * Add or replace the entry for a week. A rerun in the same week replaces it.
     *
     * @param array<string, float>|null $dist
     */
    public function upsert(string $week, ?string $floor, ?string $coreMin, ?array $dist, string $fetchedAt, string $source, ?string $state = null): void
    {
        $existing = $this->find($week);
        // A rerun that gets no data doesn't wipe a valid reading from earlier in the week.
        if ($dist === null && $existing !== null && $existing['dist'] !== null) {
            return;
        }
        $this->put([
            'week' => $week,
            'floor' => $floor,
            'core_min' => $coreMin ?? ($existing['core_min'] ?? null),
            'dist' => $dist,
            'fetched_at' => $fetchedAt,
            'source' => $source,
            'state' => $state,
        ]);
    }

    /** Record the floor and state the project evaluated for a week it has an entry for. */
    public function annotate(string $week, string $floor, string $state): void
    {
        $entry = $this->find($week);
        if ($entry !== null) {
            $this->put(['floor' => $floor, 'state' => $state] + $entry);
        }
    }

    /** @param array<string, mixed> $entry */
    private function put(array $entry): void
    {
        $byWeek = array_column($this->entries, null, 'week');
        $byWeek[$entry['week']] = $entry;
        ksort($byWeek);
        $this->entries = array_values($byWeek);
    }

    /** Keep only the most recent $weeks entries. */
    public function trim(int $weeks): void
    {
        if (count($this->entries) > $weeks) {
            $this->entries = array_slice($this->entries, -$weeks);
        }
    }

    /**
     * Combine the shared feed with this project's own history. For a week in both,
     * the feed supplies the reading and the project keeps its floor and state.
     * Weeks only the project has (fetched directly while the feed was down) are kept.
     */
    public static function mergeFeed(self $feed, self $local): self
    {
        $byWeek = array_column($local->entries, null, 'week');
        foreach ($feed->entries as $e) {
            $mine = $byWeek[$e['week']] ?? null;
            $e['floor'] = $mine['floor'] ?? null;
            $e['state'] = $mine['state'] ?? null;
            $byWeek[$e['week']] = $e;
        }
        ksort($byWeek);
        return new self(array_values($byWeek));
    }

    /**
     * Consecutive weeks, ending at $week, whose distribution meets $met.
     *
     * Weeks with no data neither count nor break the run; a week that fails
     * $met, or a week with no entry at all, ends it.
     *
     * @param callable(array<string, float>): bool $met
     */
    public function streak(string $week, callable $met): int
    {
        $byWeek = array_column($this->entries, null, 'week');
        $count = 0;
        for ($w = $week; isset($byWeek[$w]); $w = Week::addWeeks($w, -1)) {
            $dist = $byWeek[$w]['dist'];
            if ($dist === null) {
                continue;
            }
            if (!$met($dist)) {
                break;
            }
            $count++;
        }
        return $count;
    }

    /** Consecutive weeks with no valid data, ending at $week. */
    public function invalidStreak(string $week): int
    {
        $byWeek = array_column($this->entries, null, 'week');
        $count = 0;
        for ($w = $week; isset($byWeek[$w]) && $byWeek[$w]['dist'] === null; $w = Week::addWeeks($w, -1)) {
            $count++;
        }
        return $count;
    }

    /** @return array<string, mixed>|null */
    public function find(string $week): ?array
    {
        foreach ($this->entries as $e) {
            if ($e['week'] === $week) {
                return $e;
            }
        }
        return null;
    }

    /** @return array<string, mixed>|null */
    public function latest(): ?array
    {
        return $this->entries === [] ? null : $this->entries[count($this->entries) - 1];
    }

    /** @return list<array<string, mixed>> */
    public function entries(): array
    {
        return $this->entries;
    }

    /** @return list<array<string, mixed>> */
    public function lastWeeks(int $weeks): array
    {
        return array_slice($this->entries, -$weeks);
    }

    public function toJson(): string
    {
        $lines = array_map(
            fn(array $e): string => json_encode($this->forJson($e), JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR),
            $this->entries,
        );
        return "[\n" . implode(",\n", $lines) . "\n]\n";
    }

    /** @param array<string, mixed> $e */
    private function forJson(array $e): array
    {
        if (is_array($e['dist'])) {
            $e['dist'] = (object) $e['dist'];
        }
        return $e;
    }

    /**
     * Markdown table of the last $weeks entries, newest first, for $floor.
     */
    public function table(int $weeks, string $floor): string
    {
        $rows = [];
        foreach (array_reverse($this->lastWeeks($weeks)) as $e) {
            $share = $e['dist'] === null ? 'no data' : Markdown::percent(Usage::shareAtOrBelow($e['dist'], $floor)) . '%';
            $state = $e['state'] !== null ? Rules::LABELS[$e['state']] : '–';
            $rows[] = [$e['week'], $share, $e['core_min'] ?? '–', $state];
        }
        return Markdown::table(['Week', "{$floor} and older", 'Core minimum', 'State'], $rows);
    }
}
