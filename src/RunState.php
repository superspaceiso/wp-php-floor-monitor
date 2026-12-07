<?php

declare(strict_types=1);

namespace WpPhpFloorMonitor;

/**
 * The small run state kept in a hidden comment in the tracking issue body.
 *
 * Week counts are not kept here: they are derived from history.json each run.
 * The ticket map is a cache; every ticket body also carries a marker, so a lost
 * state block can't cause duplicates.
 */
final class RunState
{
    public const string MARKER = 'wp-php-floor-monitor-state';
    private const int VERSION = 1;

    /** The floor watched on the last run, to notice when the declared floor changes. */
    public ?string $floor = null;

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
        if (!preg_match(self::pattern(), $body, $m)) {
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

    /** True when $body holds a state block, i.e. the monitor wrote it. */
    public static function isIn(string $body): bool
    {
        return preg_match(self::pattern(), $body) === 1;
    }

    private static function pattern(): string
    {
        return '/<!--\s*' . preg_quote(self::MARKER, '/') . '\s+(\{.*?\})\s*-->/s';
    }

    /** @param array<string, mixed> $d */
    public static function fromArray(array $d): self
    {
        $s = new self();
        $s->floor = self::str($d['floor'] ?? null);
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
            'tickets' => (object) $this->tickets,
            'keepalive_ok' => $this->keepaliveOk,
            'last_run' => $this->lastRun,
            'last_state' => $this->lastState,
        ];
    }

    public function toComment(): string
    {
        // JSON_HEX_TAG turns > into >, so nothing in the JSON can close the comment early.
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
}
