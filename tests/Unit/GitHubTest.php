<?php

declare(strict_types=1);

namespace WpPhpFloorMonitor\Tests\Unit;

use PHPUnit\Framework\TestCase;
use WpPhpFloorMonitor\Tests\Support\FakeGitHub;

/**
 * The REST client's list handling, against the in-memory API.
 */
final class GitHubTest extends TestCase
{
    public function testMilestoneOnALaterPageIsFound(): void
    {
        $gh = new FakeGitHub();
        $gh->milestones = [];
        for ($n = 1; $n <= 250; $n++) {
            $gh->milestones[] = ['title' => "Release {$n}", 'number' => $n];
        }
        $this->assertSame(230, $gh->milestoneNumber('Release 230'));
        $this->assertNull($gh->milestoneNumber('Release 999'));
        $this->assertContains('GET repos/acme/plugin/milestones?state=open&per_page=100&page=3', $gh->calls);
    }

    public function testPagingStopsOnceFound(): void
    {
        $gh = new FakeGitHub();
        $gh->milestones = [];
        for ($n = 1; $n <= 250; $n++) {
            $gh->milestones[] = ['title' => "Release {$n}", 'number' => $n];
        }
        $gh->milestoneNumber('Release 5');
        $this->assertSame(['GET repos/acme/plugin/milestones?state=open&per_page=100&page=1'], $gh->calls);
    }

    public function testClosedTrackingIssueIsReturnedWhenNoneIsOpen(): void
    {
        $gh = new FakeGitHub();
        $gh->createIssue('PHP 7.4 usage tracker', 'body', ['php-floor:tracking']);
        $gh->closeIssue(1, 'completed', '2026-12-08T10:00:00Z');

        $found = $gh->findTrackingIssue('php-floor:tracking');
        $this->assertNotNull($found);
        $this->assertSame(1, $found['number']);
        $this->assertTrue($found['closed']);

        $gh->reopenIssue(1);
        $this->assertSame('open', $gh->issues[1]['state']);
        $this->assertFalse($gh->findTrackingIssue('php-floor:tracking')['closed'] ?? true);
    }
}
