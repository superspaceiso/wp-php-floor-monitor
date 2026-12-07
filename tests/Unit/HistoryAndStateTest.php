<?php

declare(strict_types=1);

namespace WpPhpFloorMonitor\Tests\Unit;

use PHPUnit\Framework\TestCase;
use WpPhpFloorMonitor\History;
use WpPhpFloorMonitor\RunState;
use WpPhpFloorMonitor\Usage;
use WpPhpFloorMonitor\Week;

final class HistoryAndStateTest extends TestCase
{
    public function testStateRoundTrip(): void
    {
        $s = new RunState();
        $s->floor = '7.4';
        $s->tickets['drop-php@7.4'] = ['issue' => 12, 'scope' => 'floor', 'active' => true];
        $s->keepaliveOk = '2026-12-07';
        $body = "Some text\n" . $s->toComment() . "\n";
        $back = RunState::fromIssueBody($body);
        $this->assertFalse($back->rebuilt);
        $this->assertSame(json_encode($s->toArray()), json_encode($back->toArray()));
        $this->assertSame('7.4', $back->floor);
        $this->assertSame(12, $back->tickets['drop-php@7.4']['issue']);
    }

    public function testStateCommentCantBeClosedEarly(): void
    {
        $s = new RunState();
        $s->floor = '7.4';
        $s->tickets['x@7.4'] = ['issue' => 1, 'note' => 'a --> b'];
        $comment = $s->toComment();
        $this->assertSame(1, substr_count($comment, '-->'));
        $this->assertSame('a --> b', RunState::fromIssueBody($comment)->tickets['x@7.4']['note']);
    }

    public function testCorruptBlockRebuilt(): void
    {
        $this->assertTrue(RunState::fromIssueBody('<!-- wp-php-floor-monitor-state {not json} -->')->rebuilt);
        $this->assertTrue(RunState::fromIssueBody('no block')->rebuilt);
        $this->assertFalse(RunState::fromIssueBody(null)->rebuilt);
    }

    public function testHistoryRoundTripAndTrim(): void
    {
        $h = History::empty();
        for ($i = 0; $i < 20; $i++) {
            $week = Week::addWeeks('2026-01-05', $i);
            $h->upsert($week, '7.4', '7.2', ['7.4' => 10.0 - $i * 0.3, '8.0' => 90.0 + $i * 0.3], "{$week}T06:00:00+00:00", 'test', 'watching');
        }
        $h->upsert('2026-02-02', '7.4', '7.2', null, 'x', 'test');
        $h->trim(12);
        $back = History::fromJson($h->toJson());
        $this->assertCount(12, $back->entries());
        $this->assertSame($h->entries(), $back->entries());
    }

    public function testRerunWithNoDataKeepsEarlierValidReading(): void
    {
        $h = History::empty();
        $h->upsert('2026-12-07', '7.4', '7.2', ['7.4' => 5.0, '8.0' => 95.0], 'a', 's');
        $h->upsert('2026-12-07', '7.4', null, null, 'b', 's');
        $entry = $h->find('2026-12-07');
        $this->assertNotNull($entry);
        $this->assertNotNull($entry['dist']);
    }

    public function testTableCappedAndNewestFirst(): void
    {
        $h = History::empty();
        for ($i = 0; $i < 15; $i++) {
            $h->upsert(Week::addWeeks('2026-01-05', $i), '7.4', '7.2', ['7.4' => 5.0, '8.0' => 95.0], 'x', 's', 'approaching');
        }
        $table = $h->table(12, '7.4');
        $lines = explode("\n", trim($table));
        $this->assertCount(14, $lines); // header + divider + 12
        $this->assertStringStartsWith('| 2026-04-13 | 5.0% | 7.2 | Approaching |', $lines[2]);
    }

    public function testChangingFloorRecalculatesEveryPastWeek(): void
    {
        $h = History::empty();
        $h->upsert('2026-12-07', '7.4', '7.2', ['7.4' => 5.0, '8.0' => 10.0, '8.1' => 85.0], 'x', 's');
        $e = $h->entries()[0];
        $this->assertEqualsWithDelta(5.0, Usage::shareAtOrBelow($e['dist'], '7.4'), 0.001);
        $this->assertEqualsWithDelta(15.0, Usage::shareAtOrBelow($e['dist'], '8.0'), 0.001);
        $this->assertStringContainsString('| 2026-12-07 | 15.0% |', $h->table(12, '8.0'));
    }

    public function testMergeFeedKeepsProjectFloors(): void
    {
        $feed = History::empty();
        $feed->upsert('2026-11-30', null, '7.2', ['7.4' => 6.0, '8.0' => 94.0], 'x', 'feed');
        $feed->upsert('2026-12-07', null, '7.2', ['7.4' => 5.0, '8.0' => 95.0], 'x', 'feed');
        $local = History::empty();
        $local->upsert('2026-12-07', '7.4', '7.2', null, 'x', 'local', 'invalid');
        $merged = History::mergeFeed($feed, $local);
        $this->assertNull($merged->entries()[0]['floor']);
        $this->assertSame('7.4', $merged->entries()[1]['floor']);
        $this->assertNotNull($merged->entries()[1]['dist']);
    }

    public function testMergeFeedKeepsWeeksOnlyTheProjectHas(): void
    {
        $feed = History::empty();
        $feed->upsert('2026-12-07', null, '7.2', ['7.4' => 5.0, '8.0' => 95.0], 'x', 'feed');
        $local = History::empty();
        $local->upsert('2026-11-30', '7.4', '7.2', ['7.4' => 6.0, '8.0' => 94.0], 'x', 'direct', 'approaching');
        $merged = History::mergeFeed($feed, $local);
        $this->assertSame(['2026-11-30', '2026-12-07'], array_column($merged->entries(), 'week'));
        $this->assertSame('approaching', $merged->entries()[0]['state']);
    }

    public function testWeeksMustBeMondaysAndNotInTheFuture(): void
    {
        $json = '[{"week":"2026-12-07","dist":{"7.4":5,"8.0":95}},{"week":"2026-12-08","dist":{"7.4":5,"8.0":95}},'
            . '{"week":"2026-02-30","dist":{"7.4":5,"8.0":95}},{"week":"2099-01-05","dist":{"7.4":0,"8.0":100}}]';
        $this->assertSame(['2026-12-07', '2099-01-05'], array_column(History::fromJson($json)->entries(), 'week'));
        $this->assertSame(['2026-12-07'], array_column(History::fromJson($json, '2026-12-07')->entries(), 'week'));
    }

    public function testStreakCountsConsecutiveWeeksAndSkipsNoDataWeeks(): void
    {
        $h = History::empty();
        foreach ([['2026-11-16', 3.0], ['2026-11-23', 6.0], ['2026-11-30', 4.0], ['2026-12-07', null], ['2026-12-14', 4.0]] as [$week, $old]) {
            $h->upsert($week, '7.4', null, $old === null ? null : ['7.4' => $old, '8.0' => 100 - $old], 'x', 's');
        }
        $below = fn(array $d): bool => Usage::shareAtOrBelow($d, '7.4') < 5;
        $this->assertSame(2, $h->streak('2026-12-14', $below));
        // An earlier reading week counts only up to that week, so it can't add to the count.
        $this->assertSame(1, $h->streak('2026-11-30', $below));
        $this->assertSame(0, $h->invalidStreak('2026-12-14'));
        $this->assertSame(1, $h->invalidStreak('2026-12-07'));
    }

    public function testStreakStopsAtAMissingWeek(): void
    {
        $h = History::empty();
        $h->upsert('2026-01-05', '7.4', null, ['7.4' => 4.0, '8.0' => 96.0], 'x', 's');
        $h->upsert('2026-05-25', '7.4', null, ['7.4' => 4.0, '8.0' => 96.0], 'x', 's');
        $this->assertSame(1, $h->streak('2026-05-25', fn(array $d): bool => true));
    }

    public function testMalformedHistoryEntriesDropped(): void
    {
        $h = History::fromJson('[{"week":"bad"},{"week":"2026-12-07","dist":{"x":1}},{"nope":1}]');
        $this->assertCount(1, $h->entries());
        $this->assertNull($h->entries()[0]['dist']);
    }

    public function testWeekKeyIsIsoMonday(): void
    {
        $this->assertSame('2026-12-07', Week::key(new \DateTimeImmutable('2026-12-13T23:59:00Z')));
        $this->assertSame('2026-12-07', Week::key(new \DateTimeImmutable('2026-12-07T00:00:00Z')));
        $this->assertSame('2026-W50', Week::label('2026-12-07'));
        $this->assertSame('2026-12-28', Week::key(new \DateTimeImmutable('2027-01-01T12:00:00Z')));
    }
}
