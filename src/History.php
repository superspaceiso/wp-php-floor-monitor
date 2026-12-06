<?php

declare(strict_types=1);

namespace WpPhpFloorMonitor;

/**
 * history.json: one entry per ISO week, oldest first, holding the full PHP
 * version distribution so any floor's share can be recalculated for any week.
 *
 * Entry: {"week": "2026-12-07", "floor": "7.4", "core_min": "7.4",
 *         "dist": {"7.4": 4.6, ...} | null, "fetched_at": "...", "source": "..."}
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
     * Parse history.json. Malformed entries are dropped rather than failing the run.
     */
    public static function fromJson(?string $json): self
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
            if ($clean !== null) {
                $entries[$clean['week']] = $clean;
            }
        }
        ksort($entries);
        return new self(array_values($entries));
    }

    /** @return array<string, mixed>|null */
    private static function clean(mixed $entry): ?array
    {
        if (!is_array($entry) || !is_string($entry['week'] ?? null) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $entry['week'])) {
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
        $entry = [
            'week' => $week,
            'floor' => $floor,
            'core_min' => $coreMin ?? ($existing['core_min'] ?? null),
            'dist' => $dist,
            'fetched_at' => $fetchedAt,
            'source' => $source,
            'state' => $state,
        ];
        $byWeek = [];
        foreach ($this->entries as $e) {
            $byWeek[$e['week']] = $e;
        }
        $byWeek[$week] = $entry;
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
     * Use a shared feed as the source of distributions, keeping this project's
     * own floor for each week it already knew about.
     */
    public static function mergeFeed(self $feed, self $local): self
    {
        $mine = [];
        foreach ($local->entries as $e) {
            $mine[$e['week']] = $e;
        }
        $out = [];
        foreach ($feed->entries as $e) {
            $e['floor'] = $mine[$e['week']]['floor'] ?? null;
            $e['state'] = $mine[$e['week']]['state'] ?? null;
            $out[] = $e;
        }
        return new self($out);
    }

    /**
     * Combine two copies of this project's history, such as the data branch's and
     * a workflow artifact's from a run whose push was refused. For a week in both,
     * the most recently fetched entry wins; on a tie, $b's.
     */
    public static function merge(self $a, self $b): self
    {
        $byWeek = [];
        foreach ($a->entries as $e) {
            $byWeek[$e['week']] = $e;
        }
        foreach ($b->entries as $e) {
            $mine = $byWeek[$e['week']] ?? null;
            if ($mine === null || self::fetchedAt($e) >= self::fetchedAt($mine)) {
                $byWeek[$e['week']] = $e;
            }
        }
        ksort($byWeek);
        return new self(array_values($byWeek));
    }

    /** @param array<string, mixed> $e */
    private static function fetchedAt(array $e): int
    {
        $t = is_string($e['fetched_at']) ? strtotime($e['fetched_at']) : false;
        return $t === false ? 0 : $t;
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
