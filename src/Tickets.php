<?php

declare(strict_types=1);

namespace WpPhpFloorMonitor;

/**
 * Project tickets: definitions (configured or baseline), template loading and
 * validation, and the pure decision of which tickets to open or comment on.
 */
final class Tickets
{
    /** The ticket each watch gets when the config defines none for it, and its template. */
    public const array BASELINES = [
        Watch::FLOOR => [
            'id' => 'drop-php',
            'when' => ['ready', 'core_dropped'],
            'title' => 'Drop PHP {{floor}} compatibility',
            'template' => null,
            'labels' => ['php-floor:move'],
            'assignees' => [],
            'milestone' => null,
        ],
        Watch::CEILING => [
            'id' => 'add-php',
            'when' => ['ceiling_adopted'],
            'title' => 'Add PHP {{ceiling}} support',
            'template' => null,
            'labels' => ['php-floor:ceiling'],
            'assignees' => [],
            'milestone' => null,
        ],
    ];

    private const array BASELINE_TEMPLATES = [Watch::FLOOR => 'drop-php.md', Watch::CEILING => 'add-php.md'];

    /** @var list<array<string, mixed>> definitions with 'scope' and 'body' added */
    private array $definitions = [];

    /**
     * @param string $projectRoot the calling repository's checkout
     * @param string $actionRoot  this action's directory (for baseline templates)
     * @throws ConfigException on a missing template or unknown placeholder
     */
    public function __construct(Config $config, string $projectRoot, string $actionRoot)
    {
        $watches = $config->ceiling !== null ? [Watch::FLOOR, Watch::CEILING] : [Watch::FLOOR];
        $configured = [];
        foreach ($config->tickets as $t) {
            $configured[] = $t + ['scope' => self::scopeOf($t['when'])];
        }
        foreach ($watches as $watch) {
            if (!in_array($watch, array_column($configured, 'scope'), true)) {
                $configured[] = self::BASELINES[$watch] + ['scope' => $watch];
            }
        }

        foreach ($configured as $t) {
            $scope = $t['scope'];
            $allowed = $scope === Watch::CEILING
                ? array_merge(Template::FLOOR_PLACEHOLDERS, Template::CEILING_PLACEHOLDERS)
                : Template::FLOOR_PLACEHOLDERS;

            if ($t['template'] !== null) {
                $path = RepoPath::file($projectRoot, $t['template'], "Template for ticket \"{$t['id']}\"");
                $body = (string) file_get_contents($path);
                $where = $t['template'];
            } else {
                $file = self::BASELINE_TEMPLATES[$scope];
                $body = (string) file_get_contents(rtrim($actionRoot, '/') . '/templates/' . $file);
                $where = "baseline template {$file}";
            }
            Template::assertKnown($t['title'], $allowed, "title of ticket \"{$t['id']}\"");
            Template::assertKnown($body, $allowed, $where);

            $t['body'] = $body;
            $this->definitions[] = $t;
        }

        Template::assertKnown($config->trackingIssue['title'], Template::FLOOR_PLACEHOLDERS, 'tracking_issue.title');
    }

    /**
     * Which watch a ticket belongs to, from the states in its "when" (Config
     * doesn't allow floor and ceiling states in one ticket).
     *
     * @param list<string> $when
     */
    private static function scopeOf(array $when): string
    {
        return array_intersect($when, Config::CEILING_STATES) !== [] ? Watch::CEILING : Watch::FLOOR;
    }

    /** @return list<array<string, mixed>> */
    public function definitions(): array
    {
        return $this->definitions;
    }

    /**
     * The tickets to open this run: each definition whose condition holds and that
     * hasn't been opened for this floor (or ceiling) before.
     *
     * A ticket is opened once and never touched again: closing it, as completed or
     * as not planned, is the maintainers' answer. When the floor moves, the
     * monitor comments on the old floor's tickets and watches the new one.
     *
     * @param array<string, array{watch: Watch, state: string}> $watches this run's watches by id, with their states
     * @return list<array{definition: array<string, mixed>, key: string}>
     */
    public function due(RunState $state, array $watches): array
    {
        $due = [];
        foreach ($this->definitions as $def) {
            $w = $watches[$def['scope']] ?? null;
            if ($w === null) {
                continue;
            }
            $key = RunState::ticketKey($def['id'], $w['watch']->ticketScope());
            if (in_array($w['state'], $def['when'], true) && !isset($state->tickets[$key])) {
                $due[] = ['definition' => $def, 'key' => $key];
            }
        }
        return $due;
    }

    /**
     * Hidden marker added to every ticket body, so the ticket can be found again
     * even if the tracking issue's state is lost.
     */
    public static function marker(string $key): string
    {
        return "<!-- wp-php-floor-monitor:ticket {$key} -->";
    }

    /** A record for a ticket that was opened (or found by its marker). */
    public static function newRecord(int $issue, string $scope, string $today): array
    {
        return ['issue' => $issue, 'scope' => $scope, 'opened' => $today];
    }
}
