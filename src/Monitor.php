<?php

declare(strict_types=1);

namespace WpPhpFloorMonitor;

use WpPhpFloorMonitor\Chart\ChartData;
use WpPhpFloorMonitor\Chart\PhpUsageChartBuilder;
use WpPhpFloorMonitor\Chart\SvgRenderer;

/**
 * Runs one weekly check. The I/O lives in WordPressOrg and GitHub; everything
 * else is calls into the pure classes.
 *
 * history.json on the data branch is the source of truth: the week counts are
 * derived from it every run, so reruns are idempotent by construction.
 */
final class Monitor
{
    public const string HISTORY_FILE = 'history.json';
    public const string CHART_FILE = 'php-floor.svg';
    private const int INVALID_ALERT_WEEKS = 3;

    /** @var list<string> */
    private array $notes = [];
    /** @var list<string> */
    private array $warnings = [];
    /** @var list<string> */
    private array $errors = [];

    /**
     * @param array{dry_run: bool, keepalive: bool, workflow_ref: ?string, artifact_dir: string, server_url: string} $options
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
     * @return array{exit: int, outputs: array<string, string>, summary: string, errors: list<string>}
     */
    public function run(): array
    {
        $today = $this->now->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d');
        $thisWeek = Week::key($this->now);
        foreach ($this->config->deprecations() as $message) {
            $this->warnings[] = $message;
        }

        // 1. Floor: declared values must agree with each other and with config.
        $declared = $this->floorSources->read($this->config->floorSources());
        $floor = FloorSources::agree($declared, $this->config->floor());
        $branch = $this->config->dataBranch();
        if ($branch === $this->github->defaultBranch()) {
            throw new ConfigException("data_branch \"{$branch}\" is the repository's default branch; pick a branch used only for the monitor's data");
        }

        // 2. Data: shared feed, or WordPress.org directly.
        [$readingWeek, $dist, $coreMin, $source, $fetchError, $feed] = $this->fetch($thisWeek);

        // 3. Tracking issue, run state and this project's history.
        $tracking = $this->github->findTrackingIssue($this->config->trackingIssue()['labels'][0]);
        $state = RunState::fromIssueBody($tracking['body'] ?? null);
        if ($state->rebuilt) {
            $this->notes[] = 'The hidden run state was missing or unreadable, so it was rebuilt. Week counts come from the history and are unaffected; tickets are found again by the marker in their bodies.';
        }
        $localHistory = History::fromJson($this->github->getFile($branch, self::HISTORY_FILE), $thisWeek);

        // 4. Has the declared floor changed? Comment on the old floor's tickets and start watching the new one.
        $floorComments = $this->floorMoved($state, $floor, $declared);
        $state->floor = $floor;

        // 5. History: one entry per week; a rerun replaces it, but no data never replaces a valid reading.
        $history = $feed !== null ? History::mergeFeed($feed, $localHistory) : $localHistory;
        $history->upsert($readingWeek, $floor, $coreMin, $dist, $this->now->format(DATE_ATOM), $source);
        $entry = $history->find($readingWeek);
        $dist = $entry['dist'] ?? null;
        $coreMin = $entry['core_min'] ?? null;

        // 6. States, with the week counts derived from the history.
        $share = $dist === null ? null : Usage::shareAtOrBelow($dist, $floor);
        $weeksBelow = $history->streak($readingWeek, fn(array $d): bool => Usage::shareAtOrBelow($d, $floor) < $this->config->readyBelow());
        $floorState = Rules::floorState($share, $coreMin, $floor, $weeksBelow, $this->config->warnBelow(), $this->config->consecutiveWeeks());
        $ceiling = $this->config->ceilingConfig();
        $ceilingShare = null;
        $ceilingState = null;
        $weeksAbove = 0;
        if ($ceiling !== null) {
            $ceilingShare = $dist === null ? null : Usage::shareAtOrAbove($dist, $ceiling['version']);
            $weeksAbove = $history->streak($readingWeek, fn(array $d): bool => Usage::shareAtOrAbove($d, $ceiling['version']) >= (float) $ceiling['ready_above_percent']);
            $ceilingState = Rules::ceilingState($ceilingShare, $weeksAbove, $ceiling);
        }
        if ($dist === null) {
            $this->notes[] = 'No data this week (' . Markdown::escape((string) $fetchError) . '). The count neither advances nor resets.';
        }
        $invalidWeeks = $history->invalidStreak($readingWeek);
        if ($invalidWeeks >= self::INVALID_ALERT_WEEKS) {
            $this->errors[] = "No valid WordPress.org data for {$invalidWeeks} weeks in a row.";
            $this->notes[] = "No valid data for {$invalidWeeks} weeks in a row. The workflow fails so maintainers are emailed.";
        }
        $history->annotate($readingWeek, $floor, $floorState);
        $history->trim($this->config->historyWeeks());
        $this->suggestCeiling($history, $dist);

        // 7. Chart and history to the data branch in one commit, before the issue links to it.
        $chartUrl = $this->publish($history, $floor, $today);

        // Make sure the tracking issue exists so tickets can link to it. It's created
        // with the state block, so it's recognised even if this run stops early.
        $trackingTitle = Template::render($this->config->trackingIssue()['title'], ['floor' => $floor], false);
        if ($tracking === null) {
            $this->ensureLabels($this->config->trackingIssue()['labels']);
            $created = $this->github->createIssue($trackingTitle, "Setting up…\n\n" . $state->toComment() . "\n", $this->config->trackingIssue()['labels']);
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
        $trigger = Report::floorTrigger($floorState, $floor, $share, $coreMin, $this->config->readyBelow(), $this->config->warnBelow(), $weeksBelow, $this->recentShares($history, $floor, $readingWeek));
        $values = [
            'floor' => $floor,
            'next' => $this->config->next() ?? 'the next version',
            'share' => $share === null ? 'unknown' : Markdown::percent($share),
            'weeks_below' => (string) $weeksBelow,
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
        if ($ceiling !== null) {
            // Ceiling tickets get the ceiling's own trigger sentence.
            $ceilingValues = ['trigger' => Report::ceilingTrigger(
                (string) $ceilingState,
                $ceiling['version'],
                $ceilingShare,
                (float) $ceiling['notice_above_percent'],
                (float) $ceiling['ready_above_percent'],
                $weeksAbove,
            )] + $values;
        }

        foreach ($floorComments as [$issue, $text]) {
            $this->github->comment($issue, $text);
        }
        $opened = [];
        $due = $this->tickets->due($state, [
            'floor' => $floor,
            'ceiling' => $ceiling['version'] ?? null,
            'floor_state' => $floorState,
            'ceiling_state' => $ceilingState,
        ]);
        foreach ($due as ['definition' => $def, 'key' => $key]) {
            $marker = Tickets::marker($key);
            $existing = $this->github->findIssueWithMarker($marker, $def['labels'][0] ?? null);
            if ($existing !== null) {
                // Opened by an earlier run whose state was lost: adopt it, don't duplicate it.
                $state->tickets[$key] = Tickets::newRecord($existing, $def['scope'], $today);
                continue;
            }
            $v = $def['scope'] === 'ceiling' ? ($ceilingValues ?? $values) : $values;
            $title = Template::render($def['title'], $v, false);
            $body = rtrim(Template::render($def['body'], $v)) . "\n\n" . $marker . "\n";
            $this->ensureLabels($def['labels']);
            $milestone = null;
            if ($def['milestone'] !== null) {
                $milestone = $this->github->milestoneNumber($def['milestone']);
                if ($milestone === null) {
                    $this->warnings[] = "Milestone \"{$def['milestone']}\" doesn't exist; ticket {$def['id']} opened without it.";
                }
            }
            $issue = $this->github->createIssue($title, $body, $def['labels'], $def['assignees'], $milestone);
            $state->tickets[$key] = Tickets::newRecord($issue['number'], $def['scope'], $today);
            if ($issue['number'] > 0) {
                $opened[] = $issue['number'];
            }
        }

        // 9. Keepalive (before the body is written, so the date it shows is current).
        $this->keepalive($state, $today);

        // 10. Rewrite the tracking issue body in one call.
        $state->lastRun = $today;
        $state->lastState = $floorState;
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
            'consecutive' => $weeksBelow,
            'ceiling' => $ceiling['version'] ?? null,
            'ceiling_share' => $ceilingShare,
            'ceiling_state' => $ceilingState,
            'keepalive_ok' => $state->keepaliveOk,
            'notes' => $this->notes,
            'history_table' => $values['history_table'],
            'tickets' => $ticketList,
            'data_branch' => $branch,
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
        return [
            'exit' => $this->errors === [] ? 0 : 1,
            'outputs' => $outputs,
            'summary' => $this->summary($floor, $floorState, $share, $coreMin, $opened, $body),
            'errors' => $this->errors,
        ];
    }

    /**
     * @return array{0: string, 1: ?array<string, float>, 2: ?string, 3: string, 4: ?string, 5: ?History}
     *         [reading week, distribution, core minimum, source, fetch error, feed]
     */
    private function fetch(string $thisWeek): array
    {
        if ($this->config->historySource() === 'shared') {
            $feed = $this->wporg->feed($this->config->historyFeedUrl(), $this->now);
            if ($feed instanceof History) {
                $latest = $feed->latest();
                \assert($latest !== null); // feed() only returns a history with a valid latest entry
                return [$latest['week'], $latest['dist'], $latest['core_min'], 'shared-feed', null, $feed];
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
        return [$thisWeek, $stats['dist'], $core['core_min'], WordPressOrg::STATS_URL, $stats['error'], null];
    }

    /**
     * When the declared floor changes (up or down), comment on the old floor's
     * tickets and stop tracking them.
     *
     * @param array<string, string> $declared
     * @return list<array{0: int, 1: string}> [issue, comment]
     */
    private function floorMoved(RunState $state, string $floor, array $declared): array
    {
        if ($state->floor === null || $state->floor === $floor) {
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
     * Commit the chart and history. If the push is refused the run carries on,
     * so the tracking issue still updates, but fails at the end: the history is
     * the source of truth, so a week that isn't saved doesn't count.
     */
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
        $branch = $this->config->dataBranch();
        try {
            $this->github->commitFiles($branch, [self::CHART_FILE => $svg, self::HISTORY_FILE => $history->toJson()], "Update PHP usage history ({$today})");
        } catch (GitHubException $e) {
            $this->errors[] = "Could not save the history to the `{$branch}` branch: {$e->getMessage()}. "
                . 'If a repository rule protects it, let this workflow push to it or set data_branch to a branch it can write.';
            $this->notes[] = "This week's reading couldn't be saved: pushing to the `{$branch}` branch failed ("
                . Markdown::escape($e->getMessage()) . '). It does not count towards the weeks below until the branch accepts it.';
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

    /**
     * Valid shares up to and including $week, oldest first.
     *
     * @return list<float>
     */
    private function recentShares(History $history, string $floor, string $week): array
    {
        $out = [];
        foreach ($history->entries() as $e) {
            if ($e['dist'] !== null && $e['week'] <= $week) {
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

    private function saveArtifact(string $name, string $content): void
    {
        $dir = $this->options['artifact_dir'];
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
        foreach ($this->errors as $e) {
            $s .= "\n> ❌ {$e}\n";
        }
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
