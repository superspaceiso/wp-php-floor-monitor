<?php

declare(strict_types=1);

namespace WpPhpFloorMonitor;

/**
 * The project config (.github/wp-php-floor-monitor.json), with defaults applied.
 *
 * Unknown fields, out-of-range values and bad ticket definitions throw
 * ConfigException so the run stops before anything is written.
 */
final class Config
{
    public const string DEFAULT_FEED_URL = 'https://raw.githubusercontent.com/superspaceiso/wp-php-floor-monitor/monitor-data/history.json';

    public const array FLOOR_STATES = ['approaching', 'ready', 'core_dropped'];
    public const array CEILING_STATES = ['ceiling_emerging', 'ceiling_adopted'];

    private const array DEFAULTS = [
        'floor' => null,
        'next' => null,
        'ready_below_percent' => 5,
        'warn_below_percent' => 10,
        'consecutive_weeks' => 2,
        'snooze_weeks' => 12,
        'history_weeks' => 104,
        'table_weeks' => 12,
        'show_next' => true,
        'data_branch' => 'monitor-data',
        'history_source' => 'shared',
        'history_feed_url' => self::DEFAULT_FEED_URL,
        'floor_sources' => [],
        'tracking_issue' => [
            'title' => 'PHP {{floor}} usage tracker',
            'labels' => ['php-floor:tracking'],
            'pin' => true,
        ],
        'ceiling' => null,
        'tickets' => [],
    ];

    private const array CEILING_DEFAULTS = [
        'version' => null,
        'notice_above_percent' => 1,
        'ready_above_percent' => 5,
        'consecutive_weeks' => 2,
    ];

    /** Accepted so existing configs keep working, but no longer used. */
    private const array DEPRECATED = [
        'snooze_weeks' => 'snooze_weeks is no longer used: a ticket is opened once and never reopened or commented on again, so closing it is final. Remove it from the config.',
    ];

    private const array TICKET_FIELDS = ['id', 'when', 'title', 'template', 'labels', 'assignees', 'milestone'];

    /**
     * @param array<string, mixed> $values
     * @param list<string> $deprecations
     */
    private function __construct(private array $values, private readonly array $deprecations = []) {}

    public static function fromFile(string $path): self
    {
        if (!is_file($path)) {
            throw new ConfigException("Config file not found: {$path}");
        }
        $raw = json_decode((string) file_get_contents($path), true);
        if (!is_array($raw) || array_is_list($raw) && $raw !== []) {
            throw new ConfigException("Config file is not a JSON object: {$path}");
        }
        return self::fromArray($raw);
    }

    /** @param array<string, mixed> $raw */
    public static function fromArray(array $raw): self
    {
        $unknown = array_diff(array_keys($raw), array_keys(self::DEFAULTS));
        if ($unknown !== []) {
            throw new ConfigException('Unknown config field(s): ' . implode(', ', $unknown));
        }

        $deprecations = array_values(array_intersect_key(self::DEPRECATED, $raw));
        $v = array_replace(self::DEFAULTS, $raw);
        $v['tracking_issue'] = self::parseTrackingIssue($raw['tracking_issue'] ?? []);

        $floorSources = $v['floor_sources'];
        if (!is_array($floorSources) || !array_is_list($floorSources)) {
            throw new ConfigException('floor_sources must be a list');
        }
        foreach ($floorSources as $source) {
            if (!is_string($source) || !preg_match('/^(composer|readme|theme|plugin_header:.+)$/', $source)) {
                throw new ConfigException('Unknown floor source: ' . json_encode($source));
            }
        }

        if ($v['floor'] === null && $floorSources === []) {
            throw new ConfigException('floor is required unless floor_sources is set');
        }
        foreach (['floor', 'next'] as $key) {
            if ($v[$key] !== null && !Version::isMinor($v[$key])) {
                throw new ConfigException("{$key} must be a PHP minor version such as \"7.4\"");
            }
        }

        if ($v['floor'] !== null && $v['next'] !== null && Version::compare($v['next'], $v['floor']) <= 0) {
            throw new ConfigException('next must be a newer PHP version than floor');
        }

        foreach (['ready_below_percent', 'warn_below_percent'] as $key) {
            self::assertPercent($v, $key);
        }
        if ($v['warn_below_percent'] < $v['ready_below_percent']) {
            throw new ConfigException('warn_below_percent must not be lower than ready_below_percent');
        }
        foreach (['consecutive_weeks', 'snooze_weeks', 'history_weeks', 'table_weeks'] as $key) {
            if (!is_int($v[$key]) || $v[$key] < 1) {
                throw new ConfigException("{$key} must be a whole number of at least 1");
            }
        }
        if (!is_bool($v['show_next'])) {
            throw new ConfigException('show_next must be true or false');
        }
        if (!is_string($v['data_branch']) || !self::isBranchName($v['data_branch'])) {
            throw new ConfigException('data_branch must be a branch name');
        }
        if (!in_array($v['history_source'], ['shared', 'local'], true)) {
            throw new ConfigException('history_source must be "shared" or "local"');
        }
        if (!is_string($v['history_feed_url']) || !str_starts_with($v['history_feed_url'], 'https://')) {
            throw new ConfigException('history_feed_url must be an https URL');
        }

        if ($v['ceiling'] !== null) {
            $v['ceiling'] = self::parseCeiling($v['ceiling']);
            if ($v['floor'] !== null && Version::compare($v['ceiling']['version'], $v['floor']) <= 0) {
                throw new ConfigException('ceiling.version must be a newer PHP version than floor');
            }
        }

        if (!is_array($v['tickets']) || !array_is_list($v['tickets'])) {
            throw new ConfigException('tickets must be a list');
        }
        $ids = [];
        foreach ($v['tickets'] as $i => $ticket) {
            $v['tickets'][$i] = self::parseTicket($ticket, $i, $v['ceiling'] !== null);
            $id = $v['tickets'][$i]['id'];
            if (isset($ids[$id])) {
                throw new ConfigException("Duplicate ticket id: {$id}");
            }
            $ids[$id] = true;
        }

        return new self($v, $deprecations);
    }

    /** Git's ref rules, for the characters a config should use. */
    private static function isBranchName(string $name): bool
    {
        return preg_match('#^[A-Za-z0-9._/-]+$#', $name) === 1
            && !preg_match('#(^[-/.])|(/$)|(\.\.)|(//)|(/\.)|(\.lock$)|(\.lock/)|(\.$)#', $name);
    }

    /** @return list<string> messages for deprecated fields the config still sets */
    public function deprecations(): array
    {
        return $this->deprecations;
    }

    /** @return array{title: string, labels: list<string>, pin: bool} */
    private static function parseTrackingIssue(mixed $raw): array
    {
        if (!is_array($raw)) {
            throw new ConfigException('tracking_issue must be an object');
        }
        $unknown = array_diff(array_keys($raw), ['title', 'labels', 'pin']);
        if ($unknown !== []) {
            throw new ConfigException('Unknown tracking_issue field(s): ' . implode(', ', $unknown));
        }
        $t = array_replace(self::DEFAULTS['tracking_issue'], $raw);
        if (!is_string($t['title']) || trim($t['title']) === '') {
            throw new ConfigException('tracking_issue.title must be a non-empty string');
        }
        self::assertStringList($t['labels'], 'tracking_issue.labels');
        if ($t['labels'] === []) {
            throw new ConfigException('tracking_issue.labels needs at least one label, used to find the issue');
        }
        if (!is_bool($t['pin'])) {
            throw new ConfigException('tracking_issue.pin must be true or false');
        }
        return $t;
    }

    /** @return array{version: string, notice_above_percent: int|float, ready_above_percent: int|float, consecutive_weeks: int} */
    private static function parseCeiling(mixed $raw): array
    {
        if (!is_array($raw)) {
            throw new ConfigException('ceiling must be an object');
        }
        $unknown = array_diff(array_keys($raw), array_keys(self::CEILING_DEFAULTS));
        if ($unknown !== []) {
            throw new ConfigException('Unknown ceiling field(s): ' . implode(', ', $unknown));
        }
        $c = array_replace(self::CEILING_DEFAULTS, $raw);
        if (!Version::isMinor($c['version'])) {
            throw new ConfigException('ceiling.version must be a PHP minor version such as "8.5"');
        }
        self::assertPercent($c, 'notice_above_percent', 'ceiling.');
        self::assertPercent($c, 'ready_above_percent', 'ceiling.');
        if ($c['ready_above_percent'] < $c['notice_above_percent']) {
            throw new ConfigException('ceiling.ready_above_percent must not be lower than ceiling.notice_above_percent');
        }
        if (!is_int($c['consecutive_weeks']) || $c['consecutive_weeks'] < 1) {
            throw new ConfigException('ceiling.consecutive_weeks must be a whole number of at least 1');
        }
        return $c;
    }

    /** @return array{id: string, when: list<string>, title: string, template: ?string, labels: list<string>, assignees: list<string>, milestone: ?string} */
    private static function parseTicket(mixed $raw, int $index, bool $hasCeiling): array
    {
        $where = "tickets[{$index}]";
        if (!is_array($raw)) {
            throw new ConfigException("{$where} must be an object");
        }
        $unknown = array_diff(array_keys($raw), self::TICKET_FIELDS);
        if ($unknown !== []) {
            throw new ConfigException("Unknown {$where} field(s): " . implode(', ', $unknown));
        }
        foreach (['id', 'when', 'title'] as $required) {
            if (!array_key_exists($required, $raw)) {
                throw new ConfigException("{$where} is missing {$required}");
            }
        }
        if (!is_string($raw['id']) || !preg_match('/^[a-z0-9][a-z0-9_-]*$/', $raw['id'])) {
            throw new ConfigException("{$where}.id must use lowercase letters, digits, - and _");
        }
        self::assertStringList($raw['when'], "{$where}.when");
        if ($raw['when'] === []) {
            throw new ConfigException("{$where}.when needs at least one state");
        }
        $allowed = array_merge(self::FLOOR_STATES, self::CEILING_STATES);
        foreach ($raw['when'] as $state) {
            if (!in_array($state, $allowed, true)) {
                throw new ConfigException("{$where}.when has unknown state \"{$state}\"; allowed: " . implode(', ', $allowed));
            }
            if (in_array($state, self::CEILING_STATES, true) && !$hasCeiling) {
                throw new ConfigException("{$where}.when uses {$state} but no ceiling is configured");
            }
        }
        $floorStates = array_intersect($raw['when'], self::FLOOR_STATES);
        $ceilingStates = array_intersect($raw['when'], self::CEILING_STATES);
        if ($floorStates !== [] && $ceilingStates !== []) {
            throw new ConfigException("{$where}.when mixes floor and ceiling states; use two tickets");
        }
        if (!is_string($raw['title']) || trim($raw['title']) === '') {
            throw new ConfigException("{$where}.title must be a non-empty string");
        }
        $template = $raw['template'] ?? null;
        if ($template !== null && (!is_string($template) || $template === '' || str_contains($template, '..'))) {
            throw new ConfigException("{$where}.template must be a path inside the repository");
        }
        $labels = $raw['labels'] ?? [];
        $assignees = $raw['assignees'] ?? [];
        self::assertStringList($labels, "{$where}.labels");
        self::assertStringList($assignees, "{$where}.assignees");
        $milestone = $raw['milestone'] ?? null;
        if ($milestone !== null && !is_string($milestone)) {
            throw new ConfigException("{$where}.milestone must be a string");
        }

        return [
            'id' => $raw['id'],
            'when' => array_values($raw['when']),
            'title' => $raw['title'],
            'template' => $template,
            'labels' => $labels,
            'assignees' => $assignees,
            'milestone' => $milestone,
        ];
    }

    /** @param array<string, mixed> $v */
    private static function assertPercent(array $v, string $key, string $prefix = ''): void
    {
        if (!is_int($v[$key]) && !is_float($v[$key]) || $v[$key] <= 0 || $v[$key] >= 100) {
            throw new ConfigException("{$prefix}{$key} must be a number between 0 and 100");
        }
    }

    private static function assertStringList(mixed $value, string $name): void
    {
        if (!is_array($value) || !array_is_list($value)) {
            throw new ConfigException("{$name} must be a list of strings");
        }
        foreach ($value as $item) {
            if (!is_string($item) || trim($item) === '') {
                throw new ConfigException("{$name} must be a list of non-empty strings");
            }
        }
    }

    public function get(string $key): mixed
    {
        return $this->values[$key];
    }

    /** Configured floor, or null when it comes only from floor_sources. */
    public function floor(): ?string
    {
        return $this->values['floor'];
    }

    public function next(): ?string
    {
        return $this->values['next'];
    }

    public function readyBelow(): float
    {
        return (float) $this->values['ready_below_percent'];
    }

    public function warnBelow(): float
    {
        return (float) $this->values['warn_below_percent'];
    }

    public function consecutiveWeeks(): int
    {
        return $this->values['consecutive_weeks'];
    }

    public function historyWeeks(): int
    {
        return $this->values['history_weeks'];
    }

    public function tableWeeks(): int
    {
        return $this->values['table_weeks'];
    }

    public function showNext(): bool
    {
        return $this->values['show_next'];
    }

    public function dataBranch(): string
    {
        return $this->values['data_branch'];
    }

    public function historySource(): string
    {
        return $this->values['history_source'];
    }

    public function historyFeedUrl(): string
    {
        return $this->values['history_feed_url'];
    }

    /** @return list<string> */
    public function floorSources(): array
    {
        return $this->values['floor_sources'];
    }

    /** @return array{title: string, labels: list<string>, pin: bool} */
    public function trackingIssue(): array
    {
        return $this->values['tracking_issue'];
    }

    /** @return array{version: string, notice_above_percent: int|float, ready_above_percent: int|float, consecutive_weeks: int}|null */
    public function ceilingConfig(): ?array
    {
        return $this->values['ceiling'];
    }

    /** @return list<array{id: string, when: list<string>, title: string, template: ?string, labels: list<string>, assignees: list<string>, milestone: ?string}> */
    public function tickets(): array
    {
        return $this->values['tickets'];
    }
}
