<?php

declare(strict_types=1);

namespace WpPhpFloorMonitor\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use WpPhpFloorMonitor\Config;
use WpPhpFloorMonitor\ConfigException;

final class ConfigTest extends TestCase
{
    public function testDefaultsApplied(): void
    {
        $c = Config::fromArray(['floor' => '7.4']);
        $this->assertSame('7.4', $c->floor());
        $this->assertEqualsWithDelta(5.0, $c->readyBelow(), PHP_FLOAT_EPSILON);
        $this->assertEqualsWithDelta(10.0, $c->warnBelow(), PHP_FLOAT_EPSILON);
        $this->assertSame(2, $c->consecutiveWeeks());
        $this->assertSame([], $c->deprecations());
        $this->assertSame(104, $c->historyWeeks());
        $this->assertSame(12, $c->tableWeeks());
        $this->assertSame('monitor-data', $c->dataBranch());
        $this->assertSame('shared', $c->historySource());
        $this->assertSame(['php-floor:tracking'], $c->trackingIssue()['labels']);
        $this->assertTrue($c->trackingIssue()['pin']);
        $this->assertSame([], $c->tickets());
        $this->assertNull($c->ceilingConfig());
    }

    public function testSpecExampleConfigLoads(): void
    {
        $c = Config::fromFile(__DIR__ . '/../fixtures/configs/multi-ticket/.github/wp-php-floor-monitor.json');
        $this->assertCount(2, $c->tickets());
        $ceiling = $c->ceilingConfig();
        $this->assertNotNull($ceiling);
        $this->assertSame('8.5', $ceiling['version']);
    }

    public function testSnoozeWeeksIsDeprecatedNotRejected(): void
    {
        $c = Config::fromArray(['floor' => '7.4', 'snooze_weeks' => 4]);
        $this->assertStringContainsString('snooze_weeks is no longer used', $c->deprecations()[0]);
        $this->assertSame('feeds/php', Config::fromArray(['floor' => '7.4', 'data_branch' => 'feeds/php'])->dataBranch());
    }

    public function testFloorOptionalWithSources(): void
    {
        $c = Config::fromArray(['floor_sources' => ['composer', 'plugin_header:my-plugin.php', 'readme']]);
        $this->assertNull($c->floor());
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function invalid(): iterable
    {
        yield 'missing floor' => [[], 'floor is required'];
        yield 'unknown field' => [['floor' => '7.4', 'flor' => 1], 'Unknown config field'];
        yield 'bad floor' => [['floor' => '7'], 'floor must be'];
        yield 'warn below ready' => [['floor' => '7.4', 'warn_below_percent' => 3], 'warn_below_percent must not be lower'];
        yield 'percent out of range' => [['floor' => '7.4', 'ready_below_percent' => 150], 'ready_below_percent'];
        yield 'zero weeks' => [['floor' => '7.4', 'consecutive_weeks' => 0], 'consecutive_weeks'];
        yield 'bad source' => [['floor_sources' => ['package.json']], 'Unknown floor source'];
        yield 'bad history source' => [['floor' => '7.4', 'history_source' => 'remote'], 'history_source'];
        yield 'ticket missing when' => [['floor' => '7.4', 'tickets' => [['id' => 'a', 'title' => 't']]], 'missing when'];
        yield 'ticket bad state' => [['floor' => '7.4', 'tickets' => [['id' => 'a', 'when' => ['soon'], 'title' => 't']]], 'unknown state'];
        yield 'ticket unknown field' => [['floor' => '7.4', 'tickets' => [['id' => 'a', 'when' => ['ready'], 'title' => 't', 'body' => 'x']]], 'Unknown tickets[0] field'];
        yield 'duplicate ids' => [['floor' => '7.4', 'tickets' => [
            ['id' => 'a', 'when' => ['ready'], 'title' => 't'],
            ['id' => 'a', 'when' => ['approaching'], 'title' => 't'],
        ]], 'Duplicate ticket id'];
        yield 'ceiling state without ceiling' => [['floor' => '7.4', 'tickets' => [['id' => 'a', 'when' => ['ceiling_adopted'], 'title' => 't']]], 'no ceiling'];
        yield 'template escapes repo' => [['floor' => '7.4', 'tickets' => [['id' => 'a', 'when' => ['ready'], 'title' => 't', 'template' => '../x.md']]], 'inside the repository'];
        yield 'next not above floor' => [['floor' => '8.0', 'next' => '7.4'], 'next must be a newer'];
        yield 'ceiling not above floor' => [['floor' => '8.0', 'ceiling' => ['version' => '8.0']], 'ceiling.version must be a newer'];
        foreach (['a..b', '-x', 'x/', 'x.lock', 'a//b', '.hidden'] as $branch) {
            yield "data_branch {$branch}" => [['floor' => '7.4', 'data_branch' => $branch], 'data_branch must be a branch name'];
        }
        yield 'unknown ceiling field' => [['floor' => '7.4', 'ceiling' => ['version' => '8.5', 'weeks' => 2]], 'Unknown ceiling field'];
    }

    /** @param array<string, mixed> $raw */
    #[DataProvider('invalid')]
    public function testInvalidConfigRejected(array $raw, string $message): void
    {
        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage($message);
        Config::fromArray($raw);
    }
}
