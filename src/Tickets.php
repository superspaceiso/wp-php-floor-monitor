<?php

declare(strict_types=1);

namespace WpPhpFloorMonitor;

/**
 * Project tickets: definitions (configured or baseline), template loading and
 * validation, and the pure decision of which tickets to open or comment on.
 */
final class Tickets
{
    public const BASELINE_FLOOR = [
        'id' => 'drop-php',
        'when' => ['ready', 'core_dropped'],
        'title' => 'Drop PHP {{floor}} compatibility',
        'template' => null,
        'labels' => ['php-floor:move'],
        'assignees' => [],
        'milestone' => null,
    ];

    public const BASELINE_CEILING = [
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
                $path = rtrim($projectRoot, '/') . '/' . ltrim($t['template'], '/');
                if (!is_file($path)) {
                    throw new ConfigException("Template for ticket \"{$t['id']}\" not found: {$t['template']}");
                }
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
     * Decide what to do with each ticket this run. Mutates the ticket records in $state.
     *
     * @param array<int, array{state: string, state_reason: ?string, closed_at: ?string}> $issues
     *        current GitHub state of every issue recorded in $state->tickets
     * @param array{floor: string, ceiling: ?string, floor_state: string, ceiling_state: ?string, today: string, week: string, snooze_weeks: int, trigger: string, ceiling_trigger: ?string} $ctx
     * @return list<array{action: 'open', definition: array<string, mixed>, key: string}|array{action: 'comment', key: string, issue: int, comment: string}>
     */
    public function plan(RunState $state, array $issues, array $ctx): array
    {
        $actions = [];
        foreach ($this->definitions as $def) {
            if ($def['scope'] === 'ceiling') {
                if ($ctx['ceiling'] === null || $ctx['ceiling_state'] === null) {
                    continue;
                }
                $scopeKey = 'ceiling-' . $ctx['ceiling'];
                $current = $ctx['ceiling_state'];
                $trigger = $ctx['ceiling_trigger'] ?? '';
            } else {
                $scopeKey = $ctx['floor'];
                $current = $ctx['floor_state'];
                $trigger = $ctx['trigger'];
            }
            $key = RunState::ticketKey($def['id'], $scopeKey);
            $triggered = in_array($current, $def['when'], true);
            $record = $state->tickets[$key] ?? null;

            if ($record === null) {
                if ($triggered) {
                    $actions[] = ['action' => 'open', 'definition' => $def, 'key' => $key];
                }
                continue;
            }

            $issue = $issues[$record['issue']] ?? null;
            $closedNotPlanned = $issue !== null && $issue['state'] === 'closed' && $issue['state_reason'] === 'not_planned';
            $closedCompleted = $issue !== null && $issue['state'] === 'closed' && !$closedNotPlanned;

            // Closing as "not planned" snoozes the ticket.
            if ($closedNotPlanned && ($record['snooze_closed_at'] ?? null) !== $issue['closed_at']) {
                $closedDay = substr((string) $issue['closed_at'], 0, 10) ?: $ctx['today'];
                $record['snoozed_until'] = Week::addWeeks($closedDay, $ctx['snooze_weeks']);
                $record['snooze_closed_at'] = $issue['closed_at'];
            }
            if ($issue !== null && $issue['state'] === 'open') {
                $record['snoozed_until'] = null;
                $record['completed_weeks'] = [];
            }

            // Closed as completed but the declared floor hasn't moved: ask after 2 runs.
            if ($def['scope'] === 'floor' && $closedCompleted && empty($record['completed_asked'])) {
                $weeks = $record['completed_weeks'] ?? [];
                if (!in_array($ctx['week'], $weeks, true)) {
                    $weeks[] = $ctx['week'];
                }
                $record['completed_weeks'] = $weeks;
                if (count($weeks) >= 2) {
                    $record['completed_asked'] = true;
                    $actions[] = [
                        'action' => 'comment',
                        'key' => $key,
                        'issue' => $record['issue'],
                        'comment' => "This issue was closed as completed, but the declared PHP floor is still {$ctx['floor']}. "
                            . 'Has the change shipped? The monitor watches the floor declared in the project files and moves on once it rises.',
                    ];
                }
            }

            $wasActive = !empty($record['active']);
            if ($triggered && !$closedCompleted) {
                $snoozedUntil = $record['snoozed_until'] ?? null;
                $snoozed = $closedNotPlanned && $snoozedUntil !== null && $ctx['today'] < $snoozedUntil;
                if ($closedNotPlanned && !$snoozed) {
                    // Snooze has run out and the condition still holds: say so, then snooze again.
                    $actions[] = ['action' => 'comment', 'key' => $key, 'issue' => $record['issue'],
                        'comment' => "The snooze has ended and this still applies.\n\n{$trigger}"];
                    $record['snoozed_until'] = Week::addWeeks($ctx['today'], $ctx['snooze_weeks']);
                } elseif (!$closedNotPlanned && !$wasActive) {
                    // Condition holds again after lapsing: comment instead of opening a duplicate.
                    $actions[] = ['action' => 'comment', 'key' => $key, 'issue' => $record['issue'],
                        'comment' => "The condition for this issue holds again.\n\n{$trigger}"];
                }
            }
            $record['active'] = $triggered;
            $state->tickets[$key] = $record;
        }
        return $actions;
    }

    /** A fresh record for a just-opened ticket. */
    public static function newRecord(int $issue, string $scope, string $today): array
    {
        return [
            'issue' => $issue,
            'scope' => $scope,
            'opened' => $today,
            'active' => true,
            'snoozed_until' => null,
            'snooze_closed_at' => null,
            'completed_weeks' => [],
            'completed_asked' => false,
        ];
    }
}
