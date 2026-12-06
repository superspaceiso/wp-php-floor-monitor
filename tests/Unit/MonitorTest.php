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
use WpPhpFloorMonitor\Tests\Support\FakeGitHub;
use WpPhpFloorMonitor\Tickets;
use WpPhpFloorMonitor\WordPressOrg;
use WpPhpFloorMonitor\Zip;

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
    private string $dataArtifacts;

    protected function setUp(): void
    {
        $this->artifacts = sys_get_temp_dir() . '/wpfm-art-' . bin2hex(random_bytes(4));
        $this->dataArtifacts = sys_get_temp_dir() . '/wpfm-data-' . bin2hex(random_bytes(4));
    }

    /**
     * @param array<string, mixed> $configOverrides
     * @return array{exit: int, outputs: array<string, string>, summary: string}
     */
    private function monitor(FakeGitHub $gh, string $date, string $stats = 'stats-php-approaching.json', string $core = 'version-check.json', array $configOverrides = ['history_source' => 'local'], string $root = self::BASELINE, bool $keepalive = true): array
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
                'artifact_dir' => $this->artifacts, 'data_artifact_dir' => $this->dataArtifacts, 'server_url' => 'https://github.com'],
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

        $this->assertSame(0, $result['exit']);
        $this->assertSame('approaching', $result['outputs']['state']);
        $this->assertSame('8.6', $result['outputs']['share']);
        $this->assertSame('[]', $result['outputs']['tickets-opened']);
        $this->assertStringContainsString('/acme/plugin/raw/monitor-data/php-floor.svg?v=2026-12-07', $result['outputs']['chart-url']);

        $t = $this->tracking($gh);
        $this->assertSame('PHP 7.4 usage tracker', $t['title']);
        $this->assertStringContainsString('Current state: **Approaching** — PHP 7.4 and older on 8.6% of WordPress sites', (string) $t['body']);
        $this->assertStringContainsString('<!-- wp-php-floor-monitor-state ', (string) $t['body']);
        $this->assertArrayHasKey('history.json', $gh->branches['monitor-data']);
        $this->assertStringStartsWith('<svg', $gh->branches['monitor-data']['php-floor.svg']);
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

        // Rerun in the same week, and the following week: no duplicate.
        $r3 = $this->monitor($gh, '2026-12-14', 'stats-php-ready.json');
        $r4 = $this->monitor($gh, '2026-12-21', 'stats-php-ready.json');
        $this->assertSame('[]', $r3['outputs']['tickets-opened']);
        $this->assertSame('[]', $r4['outputs']['tickets-opened']);
        $this->assertCount(2, $gh->issues);

        $state = RunState::fromIssueBody($this->tracking($gh)['body']);
        $this->assertSame(3, $state->consecutive);
    }

    public function testRerunReplacesTheWeeksHistoryEntry(): void
    {
        $gh = new FakeGitHub();
        $this->monitor($gh, '2026-12-07');
        $this->monitor($gh, '2026-12-09');
        $history = json_decode($gh->branches['monitor-data']['history.json'], true);
        $this->assertCount(1, $history);
        $this->assertSame('2026-12-07', $history[0]['week']);
    }

    public function testCoreDroppedOpensTicketImmediately(): void
    {
        $gh = new FakeGitHub();
        $r = $this->monitor($gh, '2026-12-07', 'stats-php.json', 'version-check-core-8.0.json');
        $this->assertSame('core_dropped', $r['outputs']['state']);
        $this->assertCount(1, json_decode($r['outputs']['tickets-opened'], true));
    }

    public function testInvalidDataIsNotZeroAndAlertsAfterThreeRuns(): void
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

        // The count from week one survived the invalid weeks.
        $this->assertSame(1, RunState::fromIssueBody($this->tracking($gh)['body'])->consecutive);
    }

    public function testNotPlannedSnoozesTheTicket(): void
    {
        $gh = new FakeGitHub();
        $this->monitor($gh, '2026-12-07', 'stats-php.json', 'version-check-core-8.0.json');
        $ticket = 2;
        $gh->closeIssue($ticket, 'not_planned', '2026-12-08T10:00:00Z');

        $this->monitor($gh, '2026-12-14', 'stats-php.json', 'version-check-core-8.0.json');
        $this->assertArrayNotHasKey($ticket, $gh->comments);
        $this->assertCount(2, $gh->issues);

        // 12 weeks after closing, the condition still holds: one comment, then snoozed again.
        $this->monitor($gh, '2027-03-08', 'stats-php.json', 'version-check-core-8.0.json');
        $comments = $gh->comments[$ticket];
        $this->assertCount(1, $comments);
        $this->monitor($gh, '2027-03-15', 'stats-php.json', 'version-check-core-8.0.json');
        $this->assertSame($comments, $gh->comments[$ticket]);
    }

    public function testClosedCompletedWithoutFloorMovingAsksAfterTwoRuns(): void
    {
        $gh = new FakeGitHub();
        $this->monitor($gh, '2026-12-07', 'stats-php.json', 'version-check-core-8.0.json');
        $gh->closeIssue(2, 'completed', '2026-12-08T10:00:00Z');
        $this->monitor($gh, '2026-12-14', 'stats-php.json', 'version-check-core-8.0.json');
        $this->assertArrayNotHasKey(2, $gh->comments);
        $this->monitor($gh, '2026-12-21', 'stats-php.json', 'version-check-core-8.0.json');
        $comments = $gh->comments[2];
        $this->assertCount(1, $comments);
        $this->assertStringContainsString('Has the change shipped?', $comments[0]);
        $this->monitor($gh, '2026-12-28', 'stats-php.json', 'version-check-core-8.0.json');
        $this->assertSame($comments, $gh->comments[2]);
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
            $this->monitor($gh, '2026-12-07', configOverrides: ['floor' => '8.0', 'history_source' => 'local'], root: self::MULTI);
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

    public function testBlockedDataBranchFallsBackToArtifact(): void
    {
        $gh = new FakeGitHub();
        $gh->refuseBranchPush = true;
        $r = $this->monitor($gh, '2026-12-07');
        $this->assertSame(0, $r['exit']);
        $this->assertSame('', $r['outputs']['chart-url']);
        $this->assertFileExists($this->dataArtifacts . '/php-floor.svg');
        $this->assertFileExists($this->dataArtifacts . '/history.json');
        $this->assertDirectoryDoesNotExist($this->artifacts);
        $this->assertStringContainsString("The chart couldn't be published", (string) $this->tracking($gh)['body']);
        $this->assertStringContainsString('the next run reads the history back from it', (string) $this->tracking($gh)['body']);
    }

    public function testNextRunReadsHistoryBackFromTheDataArtifact(): void
    {
        $gh = new FakeGitHub();
        $gh->refuseBranchPush = true;
        $this->monitor($gh, '2026-12-07', 'stats-php-ready.json');
        $this->endRun($gh, '2026-12-07T06:18:00Z');
        $this->monitor($gh, '2026-12-14', 'stats-php-ready.json');
        $this->endRun($gh, '2026-12-14T06:18:00Z');

        // The second blocked run's artifact holds both weeks, not just its own.
        $saved = json_decode((string) Zip::read($gh->artifacts[1]['zip'], 'history.json'), true);
        $this->assertSame(['2026-12-07', '2026-12-14'], array_column($saved, 'week'));
        $body = (string) $this->tracking($gh)['body'];
        $this->assertStringContainsString('| 2026-12-07 |', $body);
        $this->assertStringContainsString('read back from the `wp-php-floor-monitor-data` artifact', $body);

        // Once the push goes through, the branch gets every week.
        $gh->refuseBranchPush = false;
        $this->monitor($gh, '2026-12-21', 'stats-php-ready.json');
        $this->assertSame(['2026-12-07', '2026-12-14', '2026-12-21'], array_column(json_decode($gh->branches['monitor-data']['history.json'], true), 'week'));
    }

    public function testStaleDataArtifactDoesNotOverrideTheBranch(): void
    {
        $gh = new FakeGitHub();
        $gh->refuseBranchPush = true;
        $this->monitor($gh, '2026-12-07', 'stats-php-ready.json');
        $this->endRun($gh, '2026-12-07T06:18:00Z');
        $gh->refuseBranchPush = false;
        $this->monitor($gh, '2026-12-14', 'stats-php.json');
        // The week 1 artifact is still the newest one, but the branch has caught up with it.
        $this->monitor($gh, '2026-12-21', 'stats-php.json');
        $weeks = json_decode($gh->branches['monitor-data']['history.json'], true);
        $this->assertSame(['2026-12-07', '2026-12-14', '2026-12-21'], array_column($weeks, 'week'));
        $this->assertStringNotContainsString('read back from', (string) $this->tracking($gh)['body']);
    }

    public function testUnreadableDataArtifactsOnlyWarn(): void
    {
        $gh = new FakeGitHub();
        $gh->refuseArtifacts = true;
        $r = $this->monitor($gh, '2026-12-07');
        $this->assertSame(0, $r['exit']);
        $this->assertStringContainsString('actions: read', $r['summary']);
        $this->assertArrayHasKey('history.json', $gh->branches['monitor-data']);

        $gh = new FakeGitHub();
        $gh->artifacts[] = ['id' => 7, 'name' => 'wp-php-floor-monitor-data', 'created_at' => '2026-12-01T00:00:00Z', 'expired' => false, 'zip' => 'not a zip'];
        $r = $this->monitor($gh, '2026-12-07');
        $this->assertSame(0, $r['exit']);
        $this->assertStringContainsString('has no readable history.json', $r['summary']);
    }

    /** What action.yml does after the monitor step: upload the data fallback, then the runner's temp dir goes away. */
    private function endRun(FakeGitHub $gh, string $at): void
    {
        if (is_dir($this->dataArtifacts)) {
            $gh->uploadArtifact(Monitor::DATA_ARTIFACT, $this->dataArtifacts, $at);
            array_map(unlink(...), glob($this->dataArtifacts . '/*') ?: []);
            rmdir($this->dataArtifacts);
        }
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
        $this->monitor($gh, '2026-12-14', 'stats-php-ready.json');
        $body = $this->tracking($gh)['body'];
        $this->assertStringContainsString('rebuilt', (string) $body);
        // History is unaffected: both weeks are still there.
        $this->assertCount(2, json_decode($gh->branches['monitor-data']['history.json'], true));
    }
}
