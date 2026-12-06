<?php

declare(strict_types=1);

namespace WpPhpFloorMonitor;

/**
 * The small run state kept in a hidden comment in the tracking issue body.
 *
 * The weekly history is not kept here; it lives in history.json on the data branch.
 */
final class RunState
{
    public const MARKER = 'wp-php-floor-monitor-state';
    private const VERSION = 1;

    public ?string $floor = null;

    /** Consecutive valid weeks below ready_below_percent, including the current week. */
    public int $consecutive = 0;
    /** Week the count last included, and the count before that week. Lets a rerun re-evaluate without counting twice. */
    public ?string $countWeek = null;
    public int $countBase = 0;

    public int $invalidStreak = 0;
    public ?string $invalidWeek = null;

    /** @var array{version: ?string, consecutive: int, count_week: ?string, count_base: int} */
    public array $ceiling = ['version' => null, 'consecutive' => 0, 'count_week' => null, 'count_base' => 0];

    /**
     * Tickets opened, keyed "<id>@<floor>" or "<id>@ceiling-<version>".
     *
     * @var array<string, array<string, mixed>>
     */
    public array $tickets = [];

    public ?string $keepaliveOk = null;
    public ?string $lastRun = null;
    public ?string $lastState = null;

    /** Set when the hidden block was missing or corrupt and the state was rebuilt. */
    public bool $rebuilt = false;

    public static function fromIssueBody(?string $body): self
    {
        if ($body === null) {
            return new self();
        }
        $pattern = '/<!--\s*' . preg_quote(self::MARKER, '/') . '\s+(\{.*?\})\s*-->/s';
        if (!preg_match($pattern, $body, $m)) {
            $state = new self();
            $state->rebuilt = true;
            return $state;
        }
        $data = json_decode($m[1], true);
        if (!is_array($data) || ($data['v'] ?? null) !== self::VERSION) {
            $state = new self();
            $state->rebuilt = true;
            return $state;
        }
        return self::fromArray($data);
    }

    /** @param array<string, mixed> $d */
    public static function fromArray(array $d): self
    {
        $s = new self();
        $s->floor = self::str($d['floor'] ?? null);
        $s->consecutive = self::int($d['consecutive'] ?? 0);
        $s->countWeek = self::str($d['count_week'] ?? null);
        $s->countBase = self::int($d['count_base'] ?? 0);
        $s->invalidStreak = self::int($d['invalid_streak'] ?? 0);
        $s->invalidWeek = self::str($d['invalid_week'] ?? null);
        if (is_array($d['ceiling'] ?? null)) {
            $c = $d['ceiling'];
            $s->ceiling = [
                'version' => self::str($c['version'] ?? null),
                'consecutive' => self::int($c['consecutive'] ?? 0),
                'count_week' => self::str($c['count_week'] ?? null),
                'count_base' => self::int($c['count_base'] ?? 0),
            ];
        }
        if (is_array($d['tickets'] ?? null)) {
            foreach ($d['tickets'] as $key => $t) {
                if (is_string($key) && is_array($t) && is_int($t['issue'] ?? null)) {
                    $s->tickets[$key] = $t;
                }
            }
        }
        $s->keepaliveOk = self::str($d['keepalive_ok'] ?? null);
        $s->lastRun = self::str($d['last_run'] ?? null);
        $s->lastState = self::str($d['last_state'] ?? null);
        return $s;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'v' => self::VERSION,
            'floor' => $this->floor,
            'consecutive' => $this->consecutive,
            'count_week' => $this->countWeek,
            'count_base' => $this->countBase,
            'invalid_streak' => $this->invalidStreak,
            'invalid_week' => $this->invalidWeek,
            'ceiling' => $this->ceiling,
            'tickets' => (object) $this->tickets,
            'keepalive_ok' => $this->keepaliveOk,
            'last_run' => $this->lastRun,
            'last_state' => $this->lastState,
        ];
    }

    public function toComment(): string
    {
        // JSON_HEX_TAG turns > into \u003E, so nothing in the JSON can close the comment early.
        $json = json_encode($this->toArray(), JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_THROW_ON_ERROR);
        return '<!-- ' . self::MARKER . ' ' . $json . ' -->';
    }

    public static function ticketKey(string $id, string $scope): string
    {
        return $id . '@' . $scope;
    }

    private static function str(mixed $v): ?string
    {
        return is_string($v) ? $v : null;
    }

    private static function int(mixed $v): int
    {
        return is_int($v) && $v >= 0 ? $v : 0;
    }
}
