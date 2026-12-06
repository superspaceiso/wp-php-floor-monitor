<?php

declare(strict_types=1);

namespace WpPhpFloorMonitor\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use WpPhpFloorMonitor\History;
use WpPhpFloorMonitor\Tests\Support\ZipWriter;
use WpPhpFloorMonitor\Zip;

final class ZipTest extends TestCase
{
    public function testReadsAnArchiveWrittenByAnotherTool(): void
    {
        $zip = (string) file_get_contents(__DIR__ . '/../fixtures/artifacts/data-artifact.zip');
        $history = History::fromJson(Zip::read($zip, 'history.json'));
        $this->assertSame('2026-11-30', $history->latest()['week'] ?? null);
        $this->assertStringStartsWith('<svg', (string) Zip::read($zip, 'php-floor.svg'));
    }

    /** @return iterable<string, array{bool, bool}> */
    public static function layouts(): iterable
    {
        yield 'stored' => [false, false];
        yield 'deflated' => [true, false];
        yield 'deflated with data descriptors' => [true, true];
    }

    #[DataProvider('layouts')]
    public function testReadsEachEntry(bool $deflate, bool $descriptor): void
    {
        $files = ['a.txt' => str_repeat('hello ', 50), 'history.json' => '[]', 'empty' => ''];
        $zip = ZipWriter::build($files, $deflate, $descriptor);
        foreach ($files as $name => $content) {
            $this->assertSame($content, Zip::read($zip, $name));
        }
        $this->assertNull(Zip::read($zip, 'missing.json'));
    }

    public function testRejectsGarbageAndCorruptData(): void
    {
        $this->assertNull(Zip::read('', 'history.json'));
        $this->assertNull(Zip::read('not a zip at all', 'history.json'));

        $zip = ZipWriter::build(['history.json' => '[{"week":"2026-12-07"}]'], deflate: false);
        $this->assertNull(Zip::read(str_replace('2026-12-07', '2026-12-08', $zip), 'history.json'), 'CRC mismatch');
        $this->assertNull(Zip::read(substr($zip, 0, 20) . substr($zip, 21), 'history.json'), 'truncated');
    }
}
