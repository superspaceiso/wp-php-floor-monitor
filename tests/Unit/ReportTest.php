<?php

declare(strict_types=1);

namespace WpPhpFloorMonitor\Tests\Unit;

use PHPUnit\Framework\TestCase;
use WpPhpFloorMonitor\Config;
use WpPhpFloorMonitor\History;
use WpPhpFloorMonitor\Report;
use WpPhpFloorMonitor\Rules;
use WpPhpFloorMonitor\RunState;
use WpPhpFloorMonitor\Template;
use WpPhpFloorMonitor\Tickets;

final class ReportTest extends TestCase
{
    public function testTriggerSentences(): void
    {
        self::assertSame(
            'PHP 7.4 and older has been below 5% for 2 consecutive weeks (4.9%, 4.6%).',
            Report::floorTrigger(Rules::READY, '7.4', 4.6, '7.4', 5, 10, 2, [6.0, 4.9, 4.6])
        );
        self::assertSame(
            "WordPress core now requires PHP 8.0, above this project's floor of PHP 7.4.",
            Report::floorTrigger(Rules::CORE_DROPPED, '7.4', 20.0, '8.0', 5, 10, 0, [])
        );
    }

    public function testTrackingBodySnapshot(): void
    {
        $h = History::empty();
        $h->upsert('2026-11-30', '7.4', '7.4', ['7.4' => 9.1, '8.0' => 90.9], 'x', 's', 'approaching');
        $h->upsert('2026-12-07', '7.4', '7.4', ['7.4' => 8.6, '8.0' => 91.4], 'x', 's', 'approaching');
        $s = new RunState();
        $s->floor = '7.4';
        $body = Report::trackingBody([
            'chart_url' => 'https://github.com/acme/plugin/raw/monitor-data/php-floor.svg?v=2026-12-07',
            'floor' => '7.4', 'state' => 'approaching', 'share' => 8.6, 'core_min' => '7.4', 'today' => '2026-12-07',
            'ready_below' => 5.0, 'consecutive' => 0, 'ceiling' => null, 'ceiling_share' => null, 'ceiling_state' => null,
            'keepalive_ok' => '2026-12-07', 'notes' => [], 'history_table' => $h->table(12, '7.4'),
            'tickets' => [], 'data_branch' => 'monitor-data', 'state_comment' => $s->toComment(),
        ]);
        SnapshotAssert::matches($this, 'tracking-body.md', $body);
    }

    public function testBaselineTicketBodySnapshot(): void
    {
        $config = Config::fromArray(['floor' => '7.4']);
        $tickets = new Tickets($config, sys_get_temp_dir(), __DIR__ . '/../..');
        $def = $tickets->definitions()[0];
        self::assertSame('drop-php', $def['id']);
        $values = [
            'floor' => '7.4', 'next' => '8.0', 'share' => '4.6', 'weeks_below' => '2', 'ready_below' => '5', 'warn_below' => '10',
            'core_min' => '7.4', 'state' => 'Ready', 'date' => '2026-12-07', 'tracking_issue' => '#42', 'chart_url' => 'https://x',
            'trigger' => 'PHP 7.4 and older has been below 5% for 2 consecutive weeks (4.9%, 4.6%).', 'history_table' => '',
        ];
        self::assertSame('Drop PHP 7.4 compatibility', Template::render($def['title'], $values, false));
        SnapshotAssert::matches($this, 'baseline-ticket.md', Template::render($def['body'], $values));
    }

    public function testCeilingBaselineAddedWhenCeilingSet(): void
    {
        $config = Config::fromArray(['floor' => '7.4', 'ceiling' => ['version' => '8.5']]);
        $ids = array_column((new Tickets($config, sys_get_temp_dir(), __DIR__ . '/../..'))->definitions(), 'id');
        self::assertSame(['drop-php', 'add-php'], $ids);
    }

    public function testMissingTemplateRejectedAtLoad(): void
    {
        $config = Config::fromArray(['floor' => '7.4', 'tickets' => [['id' => 'a', 'when' => ['ready'], 'title' => 't', 'template' => 'nope.md']]]);
        $this->expectException(\WpPhpFloorMonitor\ConfigException::class);
        new Tickets($config, sys_get_temp_dir(), __DIR__ . '/../..');
    }
}
