<?php

declare(strict_types=1);

namespace WpPhpFloorMonitor\Tests\Unit;

use PHPUnit\Framework\TestCase;
use WpPhpFloorMonitor\Config;
use WpPhpFloorMonitor\ConfigException;
use WpPhpFloorMonitor\FloorSources;
use WpPhpFloorMonitor\GitHubException;
use WpPhpFloorMonitor\Monitor;
use WpPhpFloorMonitor\Options;
use WpPhpFloorMonitor\RunState;
use WpPhpFloorMonitor\Tests\Support\FakeGitHub;
use WpPhpFloorMonitor\Tests\Support\FixtureHttp;
use WpPhpFloorMonitor\Tickets;
use WpPhpFloorMonitor\WordPressOrg;

/**
 * Whole runs against recorded responses and an in-memory GitHub.
 */
final class MonitorTest extends TestCase
{
    private const string FX = __DIR__ . '/../fixtures/php-floor/';
    private const string ACTION_ROOT = __DIR__ . '/../..';
    private const string BASELINE = __DIR__ . '/../fixtures/configs/baseline';
    private const string MULTI = __DIR__ . '/../fixtures/configs/multi-ticket';

    private string $artifacts;

    protected function setUp(): void
    {
        $this->artifacts = sys_get_temp_dir() . '/wpfm-art-' . bin2hex(random_bytes(4));
    }

    /**
     * @param array<string, mixed> $configOverrides
     * @param ?string $feed JSON served as the shared feed (history_source "shared"), or null for local
     * @return array{exit: int, outputs: array<string, string>, summary: string, errors: list<string>}
     */
    private function monitor(FakeGitHub $gh, string $date, string $stats = 'stats-php-approaching.json', string $core = 'version-check.json', array $configOverrides = ['history_source' => 'local'], string $root = self::BASELINE, bool $keepalive = true, ?string $feed = null): array
    {
        $raw = json_decode((string) file_get_contents($root . '/.github/wp-php-floor-monitor.json'), true);
        $responses = [
            WordPressOrg::STATS_URL => $stats === '' ? null : self::FX . $stats,
            WordPressOrg::CORE_URL => self::FX . $core,
        ];
        if ($feed !== null) {
            $configOverrides['history_source'] = 'shared';
            $file = sys_get_temp_dir() . '/wpfm-feed-' . bin2hex(random_bytes(4)) . '.json';
            file_put_contents($file, $feed);
            $responses[Config::DEFAULT_FEED_URL] = $file;
        }
        $config = Config::fromArray(array_replace($raw, $configOverrides));
        $monitor = new Monitor(
            $config,
            new Tickets($config, $root, self::ACTION_ROOT),
            new FloorSources($root),
            new WordPressOrg(new FixtureHttp($responses)),
            $gh,
            new \DateTimeImmutable($date . 'T06:17:00Z'),
            new Options($this->artifacts, $keepalive, 'acme/plugin/.github/workflows/php-floor.yml@refs/heads/main'),
        );
        return $monitor->run();
    }

    private function tracking(FakeGitHub $gh): array
    {
        $found = null;
        foreach ($gh->issues as $issue) {
            if (in_array('php-floor:tracking', $issue['labels'], true) && $issue['state'] === 'open' && ($issue['user']['type'] ?? null) === 'Bot') {
                $found = $issue;
            }
        }
        return $found ?? self::fail('no tracking issue');
    }

    /** @return list<array<string, mixed>> */
    private function tickets(FakeGitHub $gh, string $title): array
    {
        return array_values(array_filter($gh->issues, fn(array $i): bool => $i['title'] === $title));
    }

    public function testFirstRunCreatesTrackingIssueDataBranchAndKeepalive(): void
    {
        $gh = new FakeGitHub();
        $result = $this->monitor($gh, '2026-12-07');

        $this->assertSame(0, $result['exit']);
        $this->assertSame('approaching', $result['outputs']['state']);
        $this->assertSame('8.6', $result['outputs']['share']);
        $this->assertSame('[]', $result['outputs']['tickets-opened']);
        $this->assertSame('https://github.com/acme/plugin/issues/1', $result['outputs']['chart-url']);

        $t = $this->tracking($gh);
        $this->assertSame('PHP 7.4 usage tracker', $t['title']);
        $this->assertStringContainsString('Current state: **Approaching** — PHP 7.4 and older on 8.6% of WordPress sites', (string) $t['body']);
        $this->assertStringContainsString('<!-- wp-php-floor-monitor-state ', (string) $t['body']);
        $this->assertArrayHasKey('history.json', $gh->branches['monitor-data']);
        $this->assertStringStartsWith("```mermaid\n", (string) $t['body']);
        $this->assertStringContainsString("\nxychart-beta\n", (string) $t['body']);
        $this->assertArrayNotHasKey('php-floor.svg', $gh->branches['monitor-data']);
        $this->assertSame(['php-floor.yml'], $gh->enabledWorkflows);
        $this->assertStringContainsString('Keepalive last succeeded: 2026-12-07', (string) $t['body']);
    }

    public function testRecordedWordPressOrgResponsesRunEndToEnd(): void
    {
        $gh = new FakeGitHub();
        $result = $this->monitor($gh, '2026-12-07', 'stats-php.json', 'version-check.json');

        $this->assertSame(0, $result['exit']);
        $this->assertSame('watching', $result['outputs']['state']);
        $this->assertSame('18.9', $result['outputs']['share']);
        $this->assertSame('[]', $result['outputs']['tickets-opened']);
    }

    public function testBaselineTicketOpensAfterTwoWeeksBelowFiveAndOnlyOnce(): void
    {
        $gh = new FakeGitHub();
        $r1 = $this->monitor($gh, '2026-12-07', 'stats-php-ready.json');
        $this->assertSame('approaching', $r1['outputs']['state']);
        $r2 = $this->monitor($gh, '2026-12-14', 'stats-php-ready.json');
        $this->assertSame('ready', $r2['outputs']['state']);
        $opened = json_decode($r2['outputs']['tickets-opened'], true);
        $this->assertCount(1, $opened);

        $ticket = $gh->issues[$opened[0]];
        $this->assertSame('Drop PHP 7.4 compatibility', $ticket['title']);
        $this->assertSame(['php-floor:move'], $ticket['labels']);
        $this->assertStringContainsString('PHP 7.4 and older has been below 5% for 2 consecutive weeks (4.4%, 4.4%).', (string) $ticket['body']);
        $this->assertStringContainsString('History and chart: #1', (string) $ticket['body']);
        $this->assertStringContainsString(Tickets::marker('drop-php@7.4'), (string) $ticket['body']);

        // Rerun in the same week, and the following week: no duplicate, and the rerun doesn't count twice.
        $r3 = $this->monitor($gh, '2026-12-14', 'stats-php-ready.json');
        $this->assertStringContainsString('Consecutive weeks below 5%: 2', (string) $this->tracking($gh)['body']);
        $r4 = $this->monitor($gh, '2026-12-21', 'stats-php-ready.json');
        $this->assertSame('[]', $r3['outputs']['tickets-opened']);
        $this->assertSame('[]', $r4['outputs']['tickets-opened']);
        $this->assertCount(2, $gh->issues);
        $this->assertStringContainsString('Consecutive weeks below 5%: 3', (string) $this->tracking($gh)['body']);
    }

    public function testRerunReplacesTheWeeksHistoryEntry(): void
    {
        $gh = new FakeGitHub();
        $this->monitor($gh, '2026-12-07');
        $this->monitor($gh, '2026-12-09');
        $history = json_decode($gh->branches['monitor-data']['history.json'], true);
        $this->assertCount(1, $history);
        $this->assertSame('2026-12-07', $history[0]['week']);
        $this->assertSame('approaching', $history[0]['state']);
    }

    public function testCoreDroppedOpensTicketImmediately(): void
    {
        $gh = new FakeGitHub();
        $r = $this->monitor($gh, '2026-12-07', 'stats-php.json', 'version-check-core-8.0.json');
        $this->assertSame('core_dropped', $r['outputs']['state']);
        $this->assertCount(1, json_decode($r['outputs']['tickets-opened'], true));
    }

    public function testInvalidDataIsNotZeroAndAlertsAfterThreeWeeks(): void
    {
        $gh = new FakeGitHub();
        $this->monitor($gh, '2026-12-07', 'stats-php-ready.json');
        $r = $this->monitor($gh, '2026-12-14', 'stats-php-empty.json');
        $this->assertSame('invalid', $r['outputs']['state']);
        $this->assertSame(0, $r['exit']);
        $this->assertStringContainsString('No data this week', (string) $this->tracking($gh)['body']);
        $this->assertFileExists($this->artifacts . '/raw-stats-response.json');

        $history = json_decode($gh->branches['monitor-data']['history.json'], true);
        $this->assertNull($history[1]['dist']);

        $this->monitor($gh, '2026-12-21', 'stats-php-malformed.json');
        $r = $this->monitor($gh, '2026-12-28', '');
        $this->assertSame(1, $r['exit']);
        $this->assertSame(['No valid WordPress.org data for 3 weeks in a row.'], $r['errors']);

        // The count from week one survived the invalid weeks.
        $this->assertStringContainsString('Consecutive weeks below 5%: 1', (string) $this->tracking($gh)['body']);
    }

    public function testNoDataWeekDoesNotCommentOnOpenTickets(): void
    {
        $gh = new FakeGitHub();
        $this->monitor($gh, '2026-12-07', 'stats-php-ready.json');
        $this->monitor($gh, '2026-12-14', 'stats-php-ready.json');
        $this->monitor($gh, '2026-12-21', 'stats-php-empty.json');
        $r = $this->monitor($gh, '2026-12-28', 'stats-php-ready.json');
        $this->assertSame('ready', $r['outputs']['state']);
        $this->assertSame([], $gh->comments);
        $this->assertCount(1, $this->tickets($gh, 'Drop PHP 7.4 compatibility'));
    }

    public function testClosedTicketsAreNeverReopenedOrCommentedOn(): void
    {
        foreach (['not_planned', 'completed'] as $reason) {
            $gh = new FakeGitHub();
            $this->monitor($gh, '2026-12-07', 'stats-php.json', 'version-check-core-8.0.json');
            $gh->closeIssue(2, $reason, '2026-12-08T10:00:00Z');
            foreach (['2026-12-14', '2026-12-21', '2027-03-08'] as $date) {
                $this->monitor($gh, $date, 'stats-php.json', 'version-check-core-8.0.json');
            }
            $this->assertSame([], $gh->comments, $reason);
            $this->assertCount(2, $gh->issues, $reason);
        }
    }

    public function testFloorRiseCommentsOnOldTicketAndWatchesNewFloor(): void
    {
        $root = sys_get_temp_dir() . '/wpfm-proj-' . bin2hex(random_bytes(4));
        mkdir($root . '/.github', 0o777, true);
        file_put_contents($root . '/.github/wp-php-floor-monitor.json', '{"floor_sources": ["composer", "readme"], "history_source": "local"}');
        file_put_contents($root . '/composer.json', '{"require": {"php": ">=7.4"}}');
        file_put_contents($root . '/readme.txt', "Requires PHP: 7.4\n");

        $gh = new FakeGitHub();
        $this->monitor($gh, '2026-12-07', 'stats-php.json', 'version-check-core-8.0.json', ['history_source' => 'local'], $root);
        $this->assertCount(2, $gh->issues);

        file_put_contents($root . '/composer.json', '{"require": {"php": ">=8.0"}}');
        file_put_contents($root . '/readme.txt', "Requires PHP: 8.0\n");
        $r = $this->monitor($gh, '2026-12-14', 'stats-php.json', 'version-check-core-8.0.json', ['history_source' => 'local'], $root);

        $this->assertSame('Floor is now 8.0 in composer.json and readme.txt. The monitor is now watching PHP 8.0.', $gh->comments[2][0]);
        $this->assertSame('PHP 8.0 usage tracker', $this->tracking($gh)['title']);
        $this->assertSame('watching', $r['outputs']['state']);
    }

    public function testDeclaredFloorMismatchFailsBeforeAnyWrite(): void
    {
        $gh = new FakeGitHub();
        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage('composer.json declares 7.4');
        try {
            $this->monitor($gh, '2026-12-07', configOverrides: ['floor' => '8.0', 'next' => '8.1', 'history_source' => 'local'], root: self::MULTI);
        } finally {
            $this->assertSame([], $gh->calls);
        }
    }

    public function testMultiTicketProjectOpensHeadsUpWhenApproaching(): void
    {
        $gh = new FakeGitHub();
        $r = $this->monitor($gh, '2026-12-07', root: self::MULTI);
        $opened = json_decode($r['outputs']['tickets-opened'], true);
        $this->assertCount(1, $opened);
        $issue = $gh->issues[$opened[0]];
        $this->assertSame('PHP 7.4 is under 10%: plan the move to 8.0', $issue['title']);
        $this->assertSame(['planning'], $issue['labels']);
        $this->assertStringContainsString('Ceiling: PHP 8.5 and newer on 0.3%', (string) $this->tracking($gh)['body']);
    }

    public function testCeilingTicketOpensAfterTwoWeeksWithItsOwnTrigger(): void
    {
        $gh = new FakeGitHub();
        $config = ['history_source' => 'local', 'ceiling' => ['version' => '8.3']];
        $r1 = $this->monitor($gh, '2026-12-07', 'stats-php.json', configOverrides: $config);
        $this->assertSame('[]', $r1['outputs']['tickets-opened']);
        $r2 = $this->monitor($gh, '2026-12-14', 'stats-php.json', configOverrides: $config);
        $opened = json_decode($r2['outputs']['tickets-opened'], true);
        $this->assertCount(1, $opened);

        $ticket = $gh->issues[$opened[0]];
        $this->assertSame('Add PHP 8.3 support', $ticket['title']);
        $this->assertSame(['php-floor:ceiling'], $ticket['labels']);
        $this->assertMatchesRegularExpression('/^PHP 8\.3 and newer has been at or above 5% for 2 consecutive weeks \([\d.]+%, [\d.]+%\)\./', (string) $ticket['body']);
        $this->assertStringContainsString(Tickets::marker('add-php@ceiling-8.3'), (string) $ticket['body']);
        $this->assertStringContainsString('Ceiling: PHP 8.3 and newer on', (string) $this->tracking($gh)['body']);
        $this->assertStringContainsString('· Adopted', (string) $this->tracking($gh)['body']);

        // The floor is unaffected, and a third week opens nothing new.
        $this->assertSame('watching', $r2['outputs']['state']);
        $r3 = $this->monitor($gh, '2026-12-21', 'stats-php.json', configOverrides: $config);
        $this->assertSame('[]', $r3['outputs']['tickets-opened']);
    }

    public function testRefusedDataBranchPushFailsTheRunAndTheWeekDoesNotCount(): void
    {
        $gh = new FakeGitHub();
        $gh->refuseBranchPush = true;
        $r = $this->monitor($gh, '2026-12-07', 'stats-php-ready.json');
        $this->assertSame(1, $r['exit']);
        $this->assertStringContainsString('Could not save the history to the `monitor-data` branch', $r['errors'][0]);
        $this->assertStringContainsString("This week's reading couldn't be saved", (string) $this->tracking($gh)['body']);

        // Week one was never saved, so week two is only the first week below.
        $r = $this->monitor($gh, '2026-12-14', 'stats-php-ready.json');
        $this->assertSame('approaching', $r['outputs']['state']);
    }

    public function testDataBranchCannotBeTheDefaultBranch(): void
    {
        $gh = new FakeGitHub();
        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage("is the repository's default branch");
        try {
            $this->monitor($gh, '2026-12-07', configOverrides: ['history_source' => 'local', 'data_branch' => 'main']);
        } finally {
            foreach ($gh->calls as $call) {
                $this->assertStringStartsWith('GET ', $call);
            }
        }
    }

    public function testClosedTrackingIssueIsReopenedWithItsState(): void
    {
        $gh = new FakeGitHub();
        $this->monitor($gh, '2026-12-07', 'stats-php.json', 'version-check-core-8.0.json');
        $gh->closeIssue(1, 'completed', '2026-12-08T10:00:00Z');

        $r = $this->monitor($gh, '2026-12-14', 'stats-php.json', 'version-check-core-8.0.json');
        $this->assertSame('[]', $r['outputs']['tickets-opened']);
        $this->assertCount(2, $gh->issues);
        $t = $this->tracking($gh);
        $this->assertSame(1, $t['number']);
        $this->assertStringContainsString('This issue was closed, so the monitor reopened it', (string) $t['body']);
        $this->assertStringContainsString('- #2 (drop-php, 7.4)', (string) $t['body']);

        // Only the run that reopened it says so.
        $this->monitor($gh, '2026-12-21', 'stats-php.json', 'version-check-core-8.0.json');
        $this->assertStringNotContainsString('reopened', (string) $this->tracking($gh)['body']);
    }

    public function testAnOpenTrackingIssueWinsOverAClosedOne(): void
    {
        $gh = new FakeGitHub();
        $this->monitor($gh, '2026-12-07');
        // A newer, closed copy of the tracking issue: the open one is still the one to use.
        $gh->issues[5] = array_replace($gh->issues[1], ['number' => 5, 'state' => 'closed']);

        $this->monitor($gh, '2026-12-14');
        $this->assertNotContains('PATCH repos/acme/plugin/issues/5', $gh->calls);
        $this->assertSame(1, $this->tracking($gh)['number']);
    }

    public function testRunFailingPartwayDoesNotDuplicateTickets(): void
    {
        $gh = new FakeGitHub();
        // The ticket is opened, then the tracking issue update (which records it) fails.
        $gh->failOn = '#^PATCH repos/acme/plugin/issues/1$#';
        try {
            $this->monitor($gh, '2026-12-07', 'stats-php.json', 'version-check-core-8.0.json');
            $this->fail('expected the injected failure');
        } catch (GitHubException) {
        }
        $this->assertCount(1, $this->tickets($gh, 'Drop PHP 7.4 compatibility'));

        $r = $this->monitor($gh, '2026-12-07', 'stats-php.json', 'version-check-core-8.0.json');
        $this->assertSame('[]', $r['outputs']['tickets-opened']);
        $this->assertCount(1, $this->tickets($gh, 'Drop PHP 7.4 compatibility'));
    }

    public function testLabelledIssueSomeoneElseOpenedIsNotTakenOver(): void
    {
        $gh = new FakeGitHub();
        $gh->issues[1] = ['number' => 1, 'node_id' => 'I_1', 'title' => 'My notes', 'body' => 'Please keep this text.', 'labels' => ['php-floor:tracking'],
            'assignees' => [], 'state' => 'open', 'state_reason' => null, 'closed_at' => null, 'user' => ['login' => 'someone', 'type' => 'User']];
        (fn(): int => $this->nextIssue = 2)->call($gh);
        $this->monitor($gh, '2026-12-07');
        $this->assertSame('Please keep this text.', $this->body($gh, 1));
        $this->assertSame(2, $this->tracking($gh)['number']);
    }

    private function body(FakeGitHub $gh, int $number): string
    {
        return (string) $gh->issues[$number]['body'];
    }

    public function testFeedWeeksAfterThisWeekAreIgnored(): void
    {
        $feed = json_encode([
            ['week' => '2026-12-07', 'core_min' => '7.4', 'dist' => ['7.4' => 20.0, '8.0' => 80.0], 'fetched_at' => '2026-12-07T03:23:00+00:00'],
            ['week' => '2099-01-05', 'core_min' => '7.4', 'dist' => ['7.4' => 0.0, '8.0' => 100.0], 'fetched_at' => '2099-01-05T03:23:00+00:00'],
        ]);
        $gh = new FakeGitHub();
        $r = $this->monitor($gh, '2026-12-07', feed: (string) $feed);
        $this->assertSame('20.0', $r['outputs']['share']);
        $this->assertSame(['2026-12-07'], array_column(json_decode($gh->branches['monitor-data']['history.json'], true), 'week'));
    }

    public function testWeeksFetchedDirectlyAreKeptWhenTheFeedIsBack(): void
    {
        $gh = new FakeGitHub();
        // Week one: the feed is down, so the run fetches WordPress.org itself.
        $this->monitor($gh, '2026-11-30', 'stats-php-ready.json', feed: '');
        $feed = json_encode([['week' => '2026-12-07', 'core_min' => '7.4', 'dist' => ['7.4' => 4.0, '8.0' => 96.0], 'fetched_at' => '2026-12-07T03:23:00+00:00']]);
        $r = $this->monitor($gh, '2026-12-07', feed: (string) $feed);
        $this->assertSame(['2026-11-30', '2026-12-07'], array_column(json_decode($gh->branches['monitor-data']['history.json'], true), 'week'));
        $this->assertSame('ready', $r['outputs']['state']);
    }

    public function testDeprecatedSnoozeWeeksOnlyWarns(): void
    {
        $gh = new FakeGitHub();
        $r = $this->monitor($gh, '2026-12-07', configOverrides: ['history_source' => 'local', 'snooze_weeks' => 4]);
        $this->assertSame(0, $r['exit']);
        $this->assertStringContainsString('snooze_weeks is no longer used', $r['summary']);
    }

    public function testKeepaliveWarnsWithoutActionsWrite(): void
    {
        $gh = new FakeGitHub();
        $gh->refuseWorkflowEnable = true;
        $r = $this->monitor($gh, '2026-12-07');
        $this->assertSame(0, $r['exit']);
        $this->assertStringContainsString('actions: write', $r['summary']);
        $this->assertStringContainsString('Keepalive last succeeded: never', (string) $this->tracking($gh)['body']);
    }

    public function testKeepaliveCanBeTurnedOff(): void
    {
        $gh = new FakeGitHub();
        $this->monitor($gh, '2026-12-07', keepalive: false);
        $this->assertSame([], $gh->enabledWorkflows);
    }

    public function testWorkflowFileFromRef(): void
    {
        $this->assertSame('php-floor.yml', Monitor::workflowFile('acme/plugin/.github/workflows/php-floor.yml@refs/heads/main'));
        $this->assertNull(Monitor::workflowFile('nonsense'));
        $this->assertNull(Monitor::workflowFile(null));
    }

    public function testDryRunWritesNothing(): void
    {
        $gh = new FakeGitHub(dryRun: true);
        $r = $this->monitor($gh, '2026-12-07', 'stats-php.json', 'version-check-core-8.0.json');
        $this->assertSame([], $gh->issues);
        $this->assertSame([], $gh->branches);
        $this->assertSame([], $gh->enabledWorkflows);
        foreach ($gh->calls as $call) {
            $this->assertStringStartsWith('GET ', $call);
        }
        $this->assertStringContainsString('[dry-run] Open issue "Drop PHP 7.4 compatibility"', $r['summary']);
    }

    public function testCorruptStateBlockIsRebuilt(): void
    {
        $gh = new FakeGitHub();
        $this->monitor($gh, '2026-12-07', 'stats-php-ready.json');
        $t = $this->tracking($gh);
        $gh->issues[$t['number']]['body'] = 'someone edited this';
        $r = $this->monitor($gh, '2026-12-14', 'stats-php-ready.json');
        $body = $this->tracking($gh)['body'];
        $this->assertSame($t['number'], $this->tracking($gh)['number']);
        $this->assertStringContainsString('rebuilt', (string) $body);
        // The counts come from the history, so nothing is lost: week two is ready.
        $this->assertSame('ready', $r['outputs']['state']);
        $this->assertCount(2, json_decode($gh->branches['monitor-data']['history.json'], true));
    }

    public function testStateBlockRoundTripsThroughTheTrackingIssue(): void
    {
        $gh = new FakeGitHub();
        $this->monitor($gh, '2026-12-07', 'stats-php.json', 'version-check-core-8.0.json');
        $state = RunState::fromIssueBody($this->tracking($gh)['body']);
        $this->assertSame('7.4', $state->floor);
        $this->assertSame(2, $state->tickets['drop-php@7.4']['issue']);
    }
}
