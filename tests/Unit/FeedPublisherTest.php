<?php

declare(strict_types=1);

namespace WpPhpFloorMonitor\Tests\Unit;

use PHPUnit\Framework\TestCase;
use WpPhpFloorMonitor\FeedPublisher;
use WpPhpFloorMonitor\GitHubException;
use WpPhpFloorMonitor\Tests\Support\FakeGitHub;
use WpPhpFloorMonitor\Tests\Support\FixtureHttp;
use WpPhpFloorMonitor\WordPressOrg;

final class FeedPublisherTest extends TestCase
{
    private const string FX = __DIR__ . '/../fixtures/php-floor/';

    private function publish(FakeGitHub $gh, string $date, ?string $stats = 'stats-php.json', ?bool $asApp = null): array
    {
        $http = new FixtureHttp([
            WordPressOrg::STATS_URL => $stats === null ? null : self::FX . $stats,
            WordPressOrg::CORE_URL => self::FX . 'version-check.json',
        ]);
        return (new FeedPublisher(new WordPressOrg($http), $gh, 'monitor-data', $asApp))->run(new \DateTimeImmutable($date . 'T03:23:00Z'));
    }

    public function testAppendsOneEntryPerWeek(): void
    {
        $gh = new FakeGitHub();
        $this->assertSame(0, $this->publish($gh, '2026-12-07')['exit']);
        $this->publish($gh, '2026-12-09');
        $this->publish($gh, '2026-12-14');
        $feed = json_decode($gh->branches['monitor-data']['history.json'], true);
        $this->assertSame(['2026-12-07', '2026-12-14'], array_column($feed, 'week'));
        $this->assertSame('7.4', $feed[1]['core_min']);
        $this->assertArrayNotHasKey('php-floor.svg', $gh->branches['monitor-data']);
    }

    public function testNothingIsWrittenWithoutValidData(): void
    {
        $gh = new FakeGitHub();
        $r = $this->publish($gh, '2026-12-07', 'stats-php-malformed.json');
        $this->assertSame(1, $r['exit']);
        $this->assertStringStartsWith('Feed not updated', $r['message']);
        $this->assertSame([], $gh->branches);
    }

    public function testDropsFutureAndMalformedWeeksAlreadyOnTheBranch(): void
    {
        $gh = new FakeGitHub();
        $gh->branches['monitor-data']['history.json'] = '[{"week":"2099-01-05","dist":{"7.4":0,"8.0":100}},{"week":"2026-11-30","dist":{"7.4":5,"8.0":95}}]';
        $this->publish($gh, '2026-12-07');
        $this->assertSame(['2026-11-30', '2026-12-07'], $this->weeks($gh));
    }

    /** @return list<string> */
    private function weeks(FakeGitHub $gh): array
    {
        return array_column(json_decode($gh->branches['monitor-data']['history.json'], true), 'week');
    }

    public function testARulesetRefusalSaysWhatToChange(): void
    {
        $gh = new FakeGitHub();
        $gh->branches['monitor-data']['history.json'] = '[]';
        $gh->refuseBranchPush = true;

        $r = $this->publish($gh, '2026-12-07', asApp: false);
        $this->assertSame(1, $r['exit']);
        $this->assertStringStartsWith('Feed not updated: a ruleset on the `monitor-data` branch refused the push', $r['message']);
        $this->assertStringContainsString('Cannot update this protected ref', $r['message']);
        $this->assertStringContainsString("FEED_APP_ID isn't set", $r['message']);

        $this->assertStringContainsString("the app isn't on the bypass list", $this->publish($gh, '2026-12-07', asApp: true)['message']);
        $this->assertStringContainsString('Either the feed app', $this->publish($gh, '2026-12-07')['message']);
    }

    public function testOtherGitHubErrorsStillThrow(): void
    {
        $gh = new FakeGitHub();
        $gh->failOn = '#^POST repos/acme/plugin/git/trees$#';
        $this->expectException(GitHubException::class);
        $this->publish($gh, '2026-12-07');
    }

    public function testReadsNoIssuesOrArtifacts(): void
    {
        $gh = new FakeGitHub();
        $this->publish($gh, '2026-12-07');
        foreach ($gh->calls as $call) {
            $this->assertMatchesRegularExpression('#/(contents|git)/#', $call);
        }
    }
}
