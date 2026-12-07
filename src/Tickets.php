<?php

declare(strict_types=1);

namespace WpPhpFloorMonitor;

/**
 * Project tickets: definitions (configured or baseline), template loading and
 * validation, and the pure decision of which tickets to open or comment on.
 */
final class Tickets
{
    public const array BASELINE_FLOOR = [
        'id' => 'drop-php',
        'when' => ['ready', 'core_dropped'],
        'title' => 'Drop PHP {{floor}} compatibility',
        'template' => null,
        'labels' => ['php-floor:move'],
        'assignees' => [],
        'milestone' => null,
    ];

    public const array BASELINE_CEILING = [
        'id' => 'add-php',
        'when' => ['ceiling_adopted'],
        'title' => 'Add PHP {{ceiling}} support',
        'template' => null,
        'labels' => ['php-floor:ceiling'],
        'assignees' => [],
        'milestone' => null,
    ];

    /** @var list<array<string, mixed>> definitions with 'scope' and 'body' added */
    private array $definitions = [];

    /**
     * @param string $projectRoot the calling repository's checkout
     * @param string $actionRoot  this action's directory (for baseline templates)
     * @throws ConfigException on a missing template or unknown placeholder
     */
    public function __construct(Config $config, string $projectRoot, string $actionRoot)
    {
        $configured = $config->tickets();
        $hasCeiling = $config->ceilingConfig() !== null;

        $hasFloorTicket = false;
        $hasCeilingTicket = false;
        foreach ($configured as $t) {
            if (array_intersect($t['when'], Config::CEILING_STATES) !== []) {
                $hasCeilingTicket = true;
            } else {
                $hasFloorTicket = true;
            }
        }
        if (!$hasFloorTicket) {
            $configured[] = self::BASELINE_FLOOR;
        }
        if ($hasCeiling && !$hasCeilingTicket) {
            $configured[] = self::BASELINE_CEILING;
        }

        $floorAllowed = Template::FLOOR_PLACEHOLDERS;
        $ceilingAllowed = array_merge(Template::FLOOR_PLACEHOLDERS, Template::CEILING_PLACEHOLDERS);

        foreach ($configured as $t) {
            $scope = array_intersect($t['when'], Config::CEILING_STATES) !== [] ? 'ceiling' : 'floor';
            $allowed = $scope === 'ceiling' ? $ceilingAllowed : $floorAllowed;

            if ($t['template'] !== null) {
                $path = RepoPath::file($projectRoot, $t['template'], "Template for ticket \"{$t['id']}\"");
                $body = (string) file_get_contents($path);
                $where = $t['template'];
            } else {
                $file = $scope === 'ceiling' ? 'add-php.md' : 'drop-php.md';
                $body = (string) file_get_contents(rtrim($actionRoot, '/') . '/templates/' . $file);
                $where = "baseline template {$file}";
            }
            Template::assertKnown($t['title'], $allowed, "title of ticket \"{$t['id']}\"");
            Template::assertKnown($body, $allowed, $where);

            $t['scope'] = $scope;
            $t['body'] = $body;
            $this->definitions[] = $t;
        }

        Template::assertKnown($config->trackingIssue()['title'], Template::FLOOR_PLACEHOLDERS, 'tracking_issue.title');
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
     * @param array{floor: string, ceiling: ?string, floor_state: string, ceiling_state: ?string} $ctx
     * @return list<array{definition: array<string, mixed>, key: string}>
     */
    public function due(RunState $state, array $ctx): array
    {
        $due = [];
        foreach ($this->definitions as $def) {
            if ($def['scope'] === 'ceiling') {
                if ($ctx['ceiling'] === null || $ctx['ceiling_state'] === null) {
                    continue;
                }
                $key = RunState::ticketKey($def['id'], 'ceiling-' . $ctx['ceiling']);
                $current = $ctx['ceiling_state'];
            } else {
                $key = RunState::ticketKey($def['id'], $ctx['floor']);
                $current = $ctx['floor_state'];
            }
            if (in_array($current, $def['when'], true) && !isset($state->tickets[$key])) {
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
