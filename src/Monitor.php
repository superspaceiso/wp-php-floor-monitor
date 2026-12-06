<?php

declare(strict_types=1);

namespace WpPhpFloorMonitor;

use WpPhpFloorMonitor\Chart\ChartData;
use WpPhpFloorMonitor\Chart\PhpUsageChartBuilder;
use WpPhpFloorMonitor\Chart\SvgRenderer;

/**
 * Runs one weekly check. The I/O lives in WordPressOrg and GitHub; everything
 * else is calls into the pure classes.
 */
final class Monitor
{
    public const HISTORY_FILE = 'history.json';
    public const CHART_FILE = 'php-floor.svg';
    /** Workflow artifact that carries history.json and the chart when the data branch push is refused. */
    public const DATA_ARTIFACT = 'wp-php-floor-monitor-data';
    private const INVALID_ALERT_RUNS = 3;

    /** @var list<string> */
    private array $notes = [];
    /** @var list<string> */
    private array $warnings = [];

    /**
     * @param array{dry_run: bool, keepalive: bool, workflow_ref: ?string, artifact_dir: string, data_artifact_dir: string, server_url: string} $options
     */
    public function __construct(
        private readonly Config $config,
        private readonly Tickets $tickets,
        private readonly FloorSources $floorSources,
        private readonly WordPressOrg $wporg,
        private readonly GitHub $github,
        private readonly \DateTimeImmutable $now,
        private array $options,
    ) {}

    /**
     * @return array{exit: int, outputs: array<string, string>, summary: string}
     */
    public function run(): array
    {
        $today = $this->now->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d');
        $thisWeek = Week::key($this->now);

        // 1. Floor: declared values must agree with each other and with config.
        $declared = $this->floorSources->read($this->config->floorSources());
        $floor = FloorSources::agree($declared, $this->config->floor());

        // 2. Data: shared feed, or WordPress.org directly.
        [$readingWeek, $dist, $coreMin, $source, $raw, $feed] = $this->fetch($thisWeek);

        // 3. Tracking issue and run state; local history from the data branch.
        $tracking = $this->github->findOpenIssueByLabel($this->config->trackingIssue()['labels'][0]);
        $state = RunState::fromIssueBody($tracking['body'] ?? null);
        if ($state->rebuilt) {
            $this->notes[] = 'The hidden run state was missing or unreadable, so it was rebuilt (count reset to 0). Weekly history is unaffected.';
        }
        $localHistory = $this->localHistory();

        // 4. Has the declared floor moved on? Comment on the old floor's tickets and start watching the new one.
        $floorComments = $this->floorMoved($state, $floor, $declared);
        Rules::setFloor($state, $floor);

        // 5. Trigger rules.
        $share = $dist === null ? null : Usage::shareAtOrBelow($dist, $floor);
        $floorState = Rules::evaluateFloor(
            $state,
            $readingWeek,
            $share,
            $coreMin,
            $floor,
            $this->config->readyBelow(),
            $this->config->warnBelow(),
            $this->config->consecutiveWeeks(),
        );
        $ceiling = $this->config->ceilingConfig();
        $ceilingShare = null;
        $ceilingState = null;
        if ($ceiling !== null) {
            $ceilingShare = $dist === null ? null : Usage::shareAtOrAbove($dist, $ceiling['version']);
            $ceilingState = Rules::evaluateCeiling($state, $readingWeek, $ceilingShare, $ceiling);
        }
        if ($dist === null) {
            $this->notes[] = "No data this week ({$raw['error']}). The count neither advances nor resets.";
        }

        // 6. History: one entry per week; a rerun replaces it.
        $history = $feed !== null ? History::mergeFeed($feed, $localHistory) : $localHistory;
        $history->upsert($readingWeek, $floor, $coreMin, $dist, $this->now->format(DATE_ATOM), $source, $floorState);
        $history->trim($this->config->historyWeeks());
        $this->suggestCeiling($history, $dist);

        // 7. Chart and history to the data branch in one commit, before the issue links to it.
        $chartUrl = $this->publish($history, $floor, $today);

        // Make sure the tracking issue exists so tickets can link to it.
        $trackingTitle = Template::render($this->config->trackingIssue()['title'], ['floor' => $floor], false);
        if ($tracking === null) {
            $this->ensureLabels($this->config->trackingIssue()['labels']);
            $created = $this->github->createIssue($trackingTitle, "Setting up…\n", $this->config->trackingIssue()['labels']);
            $tracking = ['number' => $created['number'], 'node_id' => $created['node_id'], 'body' => '', 'title' => $trackingTitle];
            if ($this->config->trackingIssue()['pin'] && $created['node_id'] !== '') {
                try {
                    $this->github->pinIssue($created['node_id']);
                } catch (GitHubException $e) {
                    $this->warnings[] = 'Could not pin the tracking issue: ' . $e->getMessage();
                }
            }
        }

        // 8. Tickets.
        $consecutive = $state->consecutive;
        $recent = $this->recentShares($history, $floor);
        $trigger = Report::floorTrigger($floorState, $floor, $share, $coreMin, $this->config->readyBelow(), $this->config->warnBelow(), $consecutive, $recent);
        $ceilingTrigger = $ceiling === null ? null : Report::ceilingTrigger(
            (string) $ceilingState,
            $ceiling['version'],
            $ceilingShare,
            (float) $ceiling['notice_above_percent'],
            (float) $ceiling['ready_above_percent'],
            $state->ceiling['consecutive'],
        );
        $values = [
            'floor' => $floor,
            'next' => $this->config->next() ?? 'the next version',
            'share' => $share === null ? 'unknown' : Markdown::percent($share),
            'weeks_below' => (string) $consecutive,
            'ready_below' => ChartData::num($this->config->readyBelow()),
            'warn_below' => ChartData::num($this->config->warnBelow()),
            'core_min' => $coreMin ?? 'unknown',
            'state' => Rules::LABELS[$floorState],
            'trigger' => $trigger,
            'date' => $readingWeek,
            'tracking_issue' => $tracking['number'] > 0 ? '#' . $tracking['number'] : 'the tracking issue',
            'chart_url' => $chartUrl ?? '',
            'history_table' => $history->table($this->config->tableWeeks(), $floor),
            'ceiling' => $ceiling['version'] ?? '',
            'ceiling_share' => $ceilingShare === null ? 'unknown' : Markdown::percent($ceilingShare),
        ];

        $statuses = [];
        foreach ($state->tickets as $record) {
            $n = (int) $record['issue'];
            if ($n > 0 && !isset($statuses[$n])) {
                try {
                    $statuses[$n] = $this->github->issueStatus($n);
                } catch (GitHubException $e) {
                    $this->warnings[] = "Could not read issue #{$n}: " . $e->getMessage();
                }
            }
        }
        $plan = $this->tickets->plan($state, $statuses, [
            'floor' => $floor,
            'ceiling' => $ceiling['version'] ?? null,
            'floor_state' => $floorState,
            'ceiling_state' => $ceilingState,
            'today' => $today,
            'week' => $readingWeek,
            'snooze_weeks' => $this->config->snoozeWeeks(),
            'trigger' => $trigger,
            'ceiling_trigger' => $ceilingTrigger,
        ]);

        $opened = [];
        foreach ($floorComments as [$issue, $text]) {
            $this->github->comment($issue, $text);
        }
        foreach ($plan as $action) {
            if ($action['action'] === 'open') {
                $def = $action['definition'];
                $title = Template::render($def['title'], $values, false);
                $body = Template::render($def['body'], $values);
                $this->ensureLabels($def['labels']);
                $milestone = null;
                if ($def['milestone'] !== null) {
                    $milestone = $this->github->milestoneNumber($def['milestone']);
                    if ($milestone === null) {
                        $this->warnings[] = "Milestone \"{$def['milestone']}\" doesn't exist; ticket {$def['id']} opened without it.";
                    }
                }
                $issue = $this->github->createIssue($title, $body, $def['labels'], $def['assignees'], $milestone);
                $state->tickets[$action['key']] = Tickets::newRecord($issue['number'], $def['scope'], $today);
                if ($issue['number'] > 0) {
                    $opened[] = $issue['number'];
                }
            } else {
                $this->github->comment($action['issue'], $action['comment']);
            }
        }

        // 9. Keepalive (before the body is written, so the date it shows is current).
        $this->keepalive($state, $today);

        // 10. Rewrite the tracking issue body in one call.
        $state->lastRun = $today;
        $state->lastState = $floorState;
        if (Rules::shouldAlert($state, self::INVALID_ALERT_RUNS)) {
            $this->notes[] = "No valid data for {$state->invalidStreak} runs in a row. The workflow fails so maintainers are emailed.";
        }
        $ticketList = [];
        foreach ($state->tickets as $key => $record) {
            $ticketList[] = ['issue' => $record['issue'], 'id' => strstr($key, '@', true), 'scope' => substr((string) strstr($key, '@'), 1)];
        }
        $body = Report::trackingBody([
            'chart_url' => $chartUrl,
            'floor' => $floor,
            'state' => $floorState,
            'share' => $share,
            'core_min' => $coreMin,
            'today' => $today,
            'ready_below' => $this->config->readyBelow(),
            'consecutive' => $consecutive,
            'ceiling' => $ceiling['version'] ?? null,
            'ceiling_share' => $ceilingShare,
            'ceiling_state' => $ceilingState,
            'keepalive_ok' => $state->keepaliveOk,
            'notes' => $this->notes,
            'history_table' => $values['history_table'],
            'tickets' => $ticketList,
            'data_branch' => $this->config->dataBranch(),
            'state_comment' => $state->toComment(),
        ]);
        $this->github->updateIssue($tracking['number'], $trackingTitle, $body);

        // 11. Outputs and summary.
        $outputs = [
            'state' => $floorState,
            'share' => $share === null ? '' : Markdown::percent($share),
            'tickets-opened' => json_encode($opened, JSON_THROW_ON_ERROR),
            'chart-url' => $chartUrl ?? '',
        ];
        $summary = $this->summary($floor, $floorState, $share, $coreMin, $opened, $body);
        return [
            'exit' => Rules::shouldAlert($state, self::INVALID_ALERT_RUNS) ? 1 : 0,
            'outputs' => $outputs,
            'summary' => $summary,
        ];
    }

    /**
     * @return array{0: string, 1: ?array<string, float>, 2: ?string, 3: string, 4: array{error: ?string, body: string}, 5: ?History}
     */
    private function fetch(string $thisWeek): array
    {
        if ($this->config->historySource() === 'shared') {
            $feed = $this->wporg->feed($this->config->historyFeedUrl(), $this->now);
            if ($feed instanceof History) {
                $latest = $feed->latest();
                \assert($latest !== null); // feed() only returns a history with a valid latest entry
                return [$latest['week'], $latest['dist'], $latest['core_min'], 'shared-feed', ['error' => null, 'body' => ''], $feed];
            }
            $this->notes[] = 'The shared history feed was unreachable or more than 10 days old, so this run fetched WordPress.org directly.';
        }
        $stats = $this->wporg->stats();
        $core = $this->wporg->coreMinimum();
        if ($core['error'] !== null) {
            $this->warnings[] = $core['error'] . '; the core rule is skipped this week.';
        }
        if ($stats['error'] !== null && $stats['raw'] !== '') {
            $this->saveArtifact('raw-stats-response.json', $stats['raw']);
        }
        return [$thisWeek, $stats['dist'], $core['core_min'], WordPressOrg::STATS_URL, ['error' => $stats['error'], 'body' => $stats['raw']], null];
    }

    /**
     * @param array<string, string> $declared
     * @return list<array{0: int, 1: string}> [issue, comment]
     */
    private function floorMoved(RunState $state, string $floor, array $declared): array
    {
        if ($state->floor === null || Version::compare($floor, $state->floor) <= 0) {
            return [];
        }
        $where = $declared === [] ? 'the config' : implode(' and ', array_keys($declared));
        $comments = [];
        foreach ($state->tickets as $key => $record) {
            if (($record['scope'] ?? 'floor') === 'floor' && str_ends_with($key, '@' . $state->floor)) {
                $comments[] = [(int) $record['issue'], "Floor is now {$floor} in {$where}. The monitor is now watching PHP {$floor}."];
                unset($state->tickets[$key]);
            }
        }
        $this->notes[] = "The floor moved from {$state->floor} to {$floor}.";
        return $comments;
    }

    /** @param ?array<string, float> $dist */
    private function suggestCeiling(History $history, ?array $dist): void
    {
        if ($dist === null) {
            return;
        }
        $newest = Usage::newestVersion($dist);
        $seenBefore = false;
        $entries = $history->entries();
        foreach (array_slice($entries, 0, -1) as $e) {
            if ($e['dist'] !== null && isset($e['dist'][$newest])) {
                $seenBefore = true;
                break;
            }
        }
        $ceiling = $this->config->ceilingConfig();
        if (!$seenBefore && count($entries) > 1 && ($ceiling === null || Version::compare((string) $newest, $ceiling['version']) > 0)) {
            $this->notes[] = "PHP {$newest} has appeared in the data for the first time. Consider it as the next `ceiling.version` once support is added.";
        }
    }

    /**
     * This project's history: the data branch's, merged with the newest data
     * artifact's in case earlier runs couldn't push to the branch.
     */
    private function localHistory(): History
    {
        $branch = History::fromJson($this->github->getFile($this->config->dataBranch(), self::HISTORY_FILE));
        try {
            $artifact = $this->github->latestArtifact(self::DATA_ARTIFACT);
            if ($artifact === null) {
                return $branch;
            }
            $json = Zip::read($this->github->downloadArtifact($artifact['id']), self::HISTORY_FILE);
        } catch (GitHubException $e) {
            $hint = $e->status === 403 ? ' Grant `actions: read` in the calling workflow so the run can read it.' : '';
            $this->warnings[] = 'Could not check for history saved by an earlier run whose data branch push was refused: ' . $e->getMessage() . '.' . $hint;
            return $branch;
        }
        if ($json === null) {
            $this->warnings[] = 'The `' . self::DATA_ARTIFACT . '` artifact from ' . $artifact['created_at'] . ' has no readable ' . self::HISTORY_FILE . ', so it was ignored.';
            return $branch;
        }
        $merged = History::merge($branch, History::fromJson($json));
        if ($merged->toJson() !== $branch->toJson()) {
            $this->notes[] = 'Some history the `' . $this->config->dataBranch() . '` branch is missing was read back from the `'
                . self::DATA_ARTIFACT . '` artifact of an earlier run (' . $artifact['created_at'] . ').';
        }
        return $merged;
    }

    private function publish(History $history, string $floor, string $today): ?string
    {
        $ceiling = $this->config->ceilingConfig();
        $chart = (new PhpUsageChartBuilder())->build(
            $history,
            $floor,
            $this->config->next(),
            $this->config->showNext(),
            $this->config->readyBelow(),
            $this->config->warnBelow(),
            $ceiling,
        );
        $svg = (new SvgRenderer())->render($chart);
        $files = [self::CHART_FILE => $svg, self::HISTORY_FILE => $history->toJson()];
        $branch = $this->config->dataBranch();
        try {
            $this->github->commitFiles($branch, $files, "Update PHP usage history ({$today})");
        } catch (GitHubException $e) {
            if (!in_array($e->status, [403, 404, 409, 422], true)) {
                throw $e;
            }
            foreach ($files as $name => $content) {
                $this->saveArtifact($name, $content, $this->options['data_artifact_dir']);
            }
            $this->notes[] = "The chart couldn't be published: pushing to the `{$branch}` branch was refused ({$e->getMessage()}). "
                . 'The chart and history were uploaded as the `' . self::DATA_ARTIFACT . '` workflow artifact instead, and the next run reads the history back from it.';
            return null;
        }
        $server = rtrim($this->options['server_url'], '/');
        return "{$server}/{$this->github->repo()}/raw/{$branch}/" . self::CHART_FILE . "?v={$today}";
    }

    private function keepalive(RunState $state, string $today): void
    {
        if (!$this->options['keepalive']) {
            return;
        }
        $file = self::workflowFile($this->options['workflow_ref']);
        if ($file === null) {
            $this->warnings[] = 'Keepalive skipped: could not read the workflow file from github.workflow_ref.';
            return;
        }
        try {
            $this->github->enableWorkflow($file);
            if (!$this->github->isDryRun()) {
                $state->keepaliveOk = $today;
            }
        } catch (GitHubException $e) {
            $hint = $e->status === 403 ? ' Grant `actions: write` in the calling workflow so keepalive can re-enable it.' : '';
            $this->warnings[] = 'Keepalive failed: ' . $e->getMessage() . '.' . $hint;
        }
    }

    /**
     * "owner/repo/.github/workflows/monitor.yml@refs/heads/main" → "monitor.yml"
     */
    public static function workflowFile(?string $workflowRef): ?string
    {
        if ($workflowRef === null || !preg_match('#/\.github/workflows/([^/@]+\.ya?ml)@#', $workflowRef, $m)) {
            return null;
        }
        return $m[1];
    }

    /** @return list<float> */
    private function recentShares(History $history, string $floor): array
    {
        $out = [];
        foreach ($history->entries() as $e) {
            if ($e['dist'] !== null) {
                $out[] = Usage::shareAtOrBelow($e['dist'], $floor);
            }
        }
        return $out;
    }

    /** @param list<string> $labels */
    private function ensureLabels(array $labels): void
    {
        foreach ($labels as $label) {
            $this->github->ensureLabel($label);
        }
    }

    private function saveArtifact(string $name, string $content, ?string $dir = null): void
    {
        $dir ??= $this->options['artifact_dir'];
        if (!is_dir($dir)) {
            mkdir($dir, 0o777, true);
        }
        file_put_contents($dir . '/' . $name, $content);
    }

    /** @return list<string> */
    public function warnings(): array
    {
        return $this->warnings;
    }

    /** @param list<int> $opened */
    private function summary(string $floor, string $state, ?float $share, ?string $coreMin, array $opened, string $body): string
    {
        $s = "## PHP floor monitor\n\n";
        $s .= '- Floor: PHP ' . $floor . "\n";
        $s .= '- State: **' . Rules::LABELS[$state] . "**\n";
        $s .= '- Share on the floor or older: ' . ($share === null ? 'no data' : Markdown::percent($share) . '%') . "\n";
        $s .= '- Core minimum PHP: ' . ($coreMin ?? 'unknown') . "\n";
        $s .= '- Tickets opened: ' . ($opened === [] ? 'none' : implode(', ', array_map(fn($n): string => "#{$n}", $opened))) . "\n";
        foreach ($this->warnings as $w) {
            $s .= "\n> ⚠️ {$w}\n";
        }
        if ($this->github->isDryRun()) {
            $s .= "\n### Dry run: planned writes\n\n";
            foreach ($this->github->log as $line) {
                $s .= "- {$line}\n";
            }
            $s .= "\n<details><summary>Tracking issue body</summary>\n\n````markdown\n{$body}````\n\n</details>\n";
        }
        return $s;
    }
}
