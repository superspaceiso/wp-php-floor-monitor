<?php

declare(strict_types=1);

namespace WpPhpFloorMonitor\Tests\Unit;

use PHPUnit\Framework\Assert;
use PHPUnit\Framework\TestCase;

/** Compare output with tests/snapshots/<name>. Run with UPDATE_SNAPSHOTS=1 to rewrite them. */
final class SnapshotAssert
{
    public static function matches(TestCase $test, string $name, string $actual): void
    {
        $path = __DIR__ . '/../snapshots/' . $name;
        if (getenv('UPDATE_SNAPSHOTS') === '1' || !is_file($path)) {
            file_put_contents($path, $actual);
            $test->addToAssertionCount(1);
            if (getenv('UPDATE_SNAPSHOTS') !== '1') {
                Assert::markTestIncomplete("Snapshot {$name} was missing and has been written; review and commit it.");
            }
            return;
        }
        Assert::assertSame(file_get_contents($path), $actual, "Snapshot {$name} differs; run with UPDATE_SNAPSHOTS=1 if the change is intended.");
    }
}
