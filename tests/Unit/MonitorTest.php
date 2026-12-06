<?php

declare(strict_types=1);

namespace WpPhpFloorMonitor\Tests\Unit;

use PHPUnit\Framework\TestCase;
use WpPhpFloorMonitor\Config;
use WpPhpFloorMonitor\ConfigException;
use WpPhpFloorMonitor\FixtureHttp;
use WpPhpFloorMonitor\FloorSources;
use WpPhpFloorMonitor\Monitor;
use WpPhpFloorMonitor\RunState;
use WpPhpFloorMonitor\Tickets;
use WpPhpFloorMonitor\Tests\Support\FakeGitHub;
use WpPhpFloorMonitor\WordPressOrg;

/**
 * Whole runs against recorded responses and an in-memory GitHub.
 */
final class MonitorTest extends TestCase
{
    private const FX = __DIR__ . '/../fixtures/php-floor/';
    private const ACTION_ROOT = __DIR__ . '/../..';
    private const BASELINE = __DIR__ . '/../fixtures/configs/baseline';
    private const MULTI = __DIR__ . '/../fixtures/configs/multi-ticket';

    private string $artifacts;

    protected function setUp(): void
    {
        $this->artifacts = sys_get_temp_dir() . '/wpfm-art-' . bin2hex(random_bytes(4));
    }

    /**
     * @param array<string, mixed> $configOverrides
     * @return array{exit: int, outputs: array<string, string>, summary: string}
     */
    private function monitor(FakeGitHub $gh, string $date, string $stats = 'stats-php.json', string $core = 'version-check.json', array $configOverrides = ['history_source' => 'local'], string $root = self::BASELINE, bool $keepalive = true): array
    {
        $raw = json_decode((string) file_get_contents($root . '/.github/wp-php-floor-monitor.json'), true);
        $config = Config::fromArray(array_replace($raw, $configOverrides));
        $http = new FixtureHttp([
            WordPressOrg::STATS_URL => $stats === '' ? null : self::FX . $stats,
            WordPressOrg::CORE_URL => self::FX . $core,
        ]);
        $monitor = new Monitor(
            $config,
            new Tickets($config, $root, self::ACTION_ROOT),
            new FloorSources($root),
            new WordPressOrg($http),
            $gh,
            new \DateTimeImmutable($date . 'T06:17:00Z'),
            ['dry_run' => $gh->isDryRun(), 'keepalive' => $keepalive, 'workflow_ref' => 'acme/plugin/.github/workflows/php-floor.yml@refs/heads/main',
             'artifact_dir' => $this->artifacts, 'server_url' => 'https://github.com'],
        );
        return $monitor->run();
    }

    private function tracking(FakeGitHub $gh): array
    {
        foreach ($gh->issues as $issue) {
            if (in_array('php-floor:tracking', $issue['labels'], true)) {
                return $issue;
            }
        }
        self::fail('no tracking issue');
    }

    public function testFirstRunCreatesTrackingIssueDataBranchAndKeepalive(): void
    {
        $gh = new FakeGitHub();
        $result = $this->monitor($gh, '2026-12-07');

        self::assertSame(0, $result['exit']);
        self::assertSame('approaching', $result['outputs']['state']);
        self::assertSame('8.6', $result['outputs']['share']);
        self::assertSame('[]', $result['outputs']['tickets-opened']);
        self::assertStringContainsString('/acme/plugin/raw/monitor-data/php-floor.svg?v=2026-12-07', $result['outputs']['chart-url']);

        $t = $this->tracking($gh);
        self::assertSame('PHP 7.4 usage tracker', $t['title']);
        self::assertStringContainsString('Current state: **Approaching** — PHP 7.4 and older on 8.6% of WordPress sites', $t['body']);
        self::assertStringContainsString('<!-- wp-php-floor-monitor-state ', $t['body']);
        self::assertArrayHasKey('history.json', $gh->branches['monitor-data']);
        self::assertStringStartsWith('<svg', $gh->branches['monitor-data']['php-floor.svg']);
        self::assertSame(['php-floor.yml'], $gh->enabledWorkflows);
        self::assertStringContainsString('Keepalive last succeeded: 2026-12-07', $t['body']);
    }

    public function testBaselineTicketOpensAfterTwoWeeksBelowFiveAndOnlyOnce(): void
    {
        $gh = new FakeGitHub();
        $r1 = $this->monitor($gh, '2026-12-07', 'stats-php-ready.json');
        self::assertSame('approaching', $r1['outputs']['state']);
        $r2 = $this->monitor($gh, '2026-12-14', 'stats-php-ready.json');
        self::assertSame('ready', $r2['outputs']['state']);
        $opened = json_decode($r2['outputs']['tickets-opened'], true);
        self::assertCount(1, $opened);

        $ticket = $gh->issues[$opened[0]];
        self::assertSame('Drop PHP 7.4 compatibility', $ticket['title']);
        self::assertSame(['php-floor:move'], $ticket['labels']);
        self::assertStringContainsString('PHP 7.4 and older has been below 5% for 2 consecutive weeks (4.4%, 4.4%).', $ticket['body']);
        self::assertStringContainsString('History and chart: #1', $ticket['body']);

        // Rerun in the same week, and the following week: no duplicate.
        $r3 = $this->monitor($gh, '2026-12-14', 'stats-php-ready.json');
        $r4 = $this->monitor($gh, '2026-12-21', 'stats-php-ready.json');
        self::assertSame('[]', $r3['outputs']['tickets-opened']);
        self::assertSame('[]', $r4['outputs']['tickets-opened']);
        self::assertCount(2, $gh->issues);

        $state = RunState::fromIssueBody($this->tracking($gh)['body']);
        self::assertSame(3, $state->consecutive);
    }

    public function testRerunReplacesTheWeeksHistoryEntry(): void
    {
        $gh = new FakeGitHub();
        $this->monitor($gh, '2026-12-07');
        $this->monitor($gh, '2026-12-09');
        $history = json_decode($gh->branches['monitor-data']['history.json'], true);
        self::assertCount(1, $history);
        self::assertSame('2026-12-07', $history[0]['week']);
    }

    public function testCoreDroppedOpensTicketImmediately(): void
    {
        $gh = new FakeGitHub();
        $r = $this->monitor($gh, '2026-12-07', 'stats-php.json', 'version-check-core-8.0.json');
        self::assertSame('core_dropped', $r['outputs']['state']);
        self::assertCount(1, json_decode($r['outputs']['tickets-opened'], true));
    }

    public function testInvalidDataIsNotZeroAndAlertsAfterThreeRuns(): void
    {
        $gh = new FakeGitHub();
        $this->monitor($gh, '2026-12-07', 'stats-php-ready.json');
        $r = $this->monitor($gh, '2026-12-14', 'stats-php-empty.json');
        self::assertSame('invalid', $r['outputs']['state']);
        self::assertSame(0, $r['exit']);
        self::assertStringContainsString('No data this week', $this->tracking($gh)['body']);
        self::assertFileExists($this->artifacts . '/raw-stats-response.json');

        $history = json_decode($gh->branches['monitor-data']['history.json'], true);
        self::assertNull($history[1]['dist']);

        $this->monitor($gh, '2026-12-21', 'stats-php-malformed.json');
        $r = $this->monitor($gh, '2026-12-28', '');
        self::assertSame(1, $r['exit']);

        // The count from week one survived the invalid weeks.
        self::assertSame(1, RunState::fromIssueBody($this->tracking($gh)['body'])->consecutive);
    }

    public function testNotPlannedSnoozesTheTicket(): void
    {
        $gh = new FakeGitHub();
        $this->monitor($gh, '2026-12-07', 'stats-php.json', 'version-check-core-8.0.json');
        $ticket = 2;
        $gh->closeIssue($ticket, 'not_planned', '2026-12-08T10:00:00Z');

        $this->monitor($gh, '2026-12-14', 'stats-php.json', 'version-check-core-8.0.json');
        self::assertArrayNotHasKey($ticket, $gh->comments);
        self::assertCount(2, $gh->issues);

        // 12 weeks after closing, the condition still holds: one comment, then snoozed again.
        $this->monitor($gh, '2027-03-08', 'stats-php.json', 'version-check-core-8.0.json');
        self::assertCount(1, $gh->comments[$ticket]);
        $this->monitor($gh, '2027-03-15', 'stats-php.json', 'version-check-core-8.0.json');
        self::assertCount(1, $gh->comments[$ticket]);
    }

    public function testClosedCompletedWithoutFloorMovingAsksAfterTwoRuns(): void
    {
        $gh = new FakeGitHub();
        $this->monitor($gh, '2026-12-07', 'stats-php.json', 'version-check-core-8.0.json');
        $gh->closeIssue(2, 'completed', '2026-12-08T10:00:00Z');
        $this->monitor($gh, '2026-12-14', 'stats-php.json', 'version-check-core-8.0.json');
        self::assertArrayNotHasKey(2, $gh->comments);
        $this->monitor($gh, '2026-12-21', 'stats-php.json', 'version-check-core-8.0.json');
        self::assertCount(1, $gh->comments[2]);
        self::assertStringContainsString('Has the change shipped?', $gh->comments[2][0]);
        $this->monitor($gh, '2026-12-28', 'stats-php.json', 'version-check-core-8.0.json');
        self::assertCount(1, $gh->comments[2]);
    }

    public function testFloorRiseCommentsOnOldTicketAndWatchesNewFloor(): void
    {
        $root = sys_get_temp_dir() . '/wpfm-proj-' . bin2hex(random_bytes(4));
        mkdir($root . '/.github', 0777, true);
        file_put_contents($root . '/.github/wp-php-floor-monitor.json', '{"floor_sources": ["composer", "readme"], "history_source": "local"}');
        file_put_contents($root . '/composer.json', '{"require": {"php": ">=7.4"}}');
        file_put_contents($root . '/readme.txt', "Requires PHP: 7.4\n");

        $gh = new FakeGitHub();
        $this->monitor($gh, '2026-12-07', 'stats-php.json', 'version-check-core-8.0.json', ['history_source' => 'local'], $root);
        self::assertCount(2, $gh->issues);

        file_put_contents($root . '/composer.json', '{"require": {"php": ">=8.0"}}');
        file_put_contents($root . '/readme.txt', "Requires PHP: 8.0\n");
        $r = $this->monitor($gh, '2026-12-14', 'stats-php.json', 'version-check-core-8.0.json', ['history_source' => 'local'], $root);

        self::assertSame('Floor is now 8.0 in composer.json and readme.txt. The monitor is now watching PHP 8.0.', $gh->comments[2][0]);
        self::assertSame('PHP 8.0 usage tracker', $this->tracking($gh)['title']);
        self::assertSame('watching', $r['outputs']['state']);
    }

    public function testDeclaredFloorMismatchFailsBeforeAnyWrite(): void
    {
        $gh = new FakeGitHub();
        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage('composer.json declares 7.4');
        try {
            $this->monitor($gh, '2026-12-07', configOverrides: ['floor' => '8.0', 'history_source' => 'local'], root: self::MULTI);
        } finally {
            self::assertSame([], $gh->calls);
        }
    }

    public function testMultiTicketProjectOpensHeadsUpWhenApproaching(): void
    {
        $gh = new FakeGitHub();
        $r = $this->monitor($gh, '2026-12-07', root: self::MULTI);
        $opened = json_decode($r['outputs']['tickets-opened'], true);
        self::assertCount(1, $opened);
        $issue = $gh->issues[$opened[0]];
        self::assertSame('PHP 7.4 is under 10%: plan the move to 8.0', $issue['title']);
        self::assertSame(['planning'], $issue['labels']);
        self::assertStringContainsString('Ceiling: PHP 8.5 and newer on 0.3%', $this->tracking($gh)['body']);
    }

    public function testBlockedDataBranchFallsBackToArtifact(): void
    {
        $gh = new FakeGitHub();
        $gh->refuseBranchPush = true;
        $r = $this->monitor($gh, '2026-12-07');
        self::assertSame(0, $r['exit']);
        self::assertSame('', $r['outputs']['chart-url']);
        self::assertFileExists($this->artifacts . '/php-floor.svg');
        self::assertFileExists($this->artifacts . '/history.json');
        self::assertStringContainsString("The chart couldn't be published", $this->tracking($gh)['body']);
    }

    public function testKeepaliveWarnsWithoutActionsWrite(): void
    {
        $gh = new FakeGitHub();
        $gh->refuseWorkflowEnable = true;
        $r = $this->monitor($gh, '2026-12-07');
        self::assertSame(0, $r['exit']);
        self::assertStringContainsString('actions: write', $r['summary']);
        self::assertStringContainsString('Keepalive last succeeded: never', $this->tracking($gh)['body']);
    }

    public function testKeepaliveCanBeTurnedOff(): void
    {
        $gh = new FakeGitHub();
        $this->monitor($gh, '2026-12-07', keepalive: false);
        self::assertSame([], $gh->enabledWorkflows);
    }

    public function testWorkflowFileFromRef(): void
    {
        self::assertSame('php-floor.yml', Monitor::workflowFile('acme/plugin/.github/workflows/php-floor.yml@refs/heads/main'));
        self::assertNull(Monitor::workflowFile('nonsense'));
        self::assertNull(Monitor::workflowFile(null));
    }

    public function testDryRunWritesNothing(): void
    {
        $gh = new FakeGitHub(dryRun: true);
        $r = $this->monitor($gh, '2026-12-07', 'stats-php.json', 'version-check-core-8.0.json');
        self::assertSame([], $gh->issues);
        self::assertSame([], $gh->branches);
        self::assertSame([], $gh->enabledWorkflows);
        foreach ($gh->calls as $call) {
            self::assertStringStartsWith('GET ', $call);
        }
        self::assertStringContainsString('[dry-run] Open issue "Drop PHP 7.4 compatibility"', $r['summary']);
    }

    public function testCorruptStateBlockIsRebuilt(): void
    {
        $gh = new FakeGitHub();
        $this->monitor($gh, '2026-12-07', 'stats-php-ready.json');
        $t = $this->tracking($gh);
        $gh->issues[$t['number']]['body'] = 'someone edited this';
        $this->monitor($gh, '2026-12-14', 'stats-php-ready.json');
        $body = $this->tracking($gh)['body'];
        self::assertStringContainsString('rebuilt', $body);
        // History is unaffected: both weeks are still there.
        self::assertCount(2, json_decode($gh->branches['monitor-data']['history.json'], true));
    }
}
