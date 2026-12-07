<?php

declare(strict_types=1);

namespace WpPhpFloorMonitor\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use WpPhpFloorMonitor\ConfigException;
use WpPhpFloorMonitor\FloorSources;

final class FloorSourcesTest extends TestCase
{
    /** @return iterable<string, array{string, string}> */
    public static function constraints(): iterable
    {
        yield 'caret or' => ['^7.4 || ^8.0', '7.4'];
        yield 'single pipe' => ['^8.0|^7.4', '7.4'];
        yield 'gte' => ['>=7.2', '7.2'];
        yield 'range' => ['>=7.2 <8.0', '7.2'];
        yield 'comma range' => ['>=7.3, <9', '7.3'];
        yield 'wildcard' => ['7.4.*', '7.4'];
        yield 'tilde' => ['~8.1.0', '8.1'];
        yield 'patch' => ['^7.4.3', '7.4'];
        yield 'hyphen' => ['7.4 - 8.2', '7.4'];
        yield 'greater than' => ['>7.4', '7.4'];
        yield 'major only' => ['^8', '8.0'];
    }

    #[DataProvider('constraints')]
    public function testLowestFromComposer(string $constraint, string $expected): void
    {
        $this->assertSame($expected, FloorSources::lowestFromComposer($constraint));
    }

    public function testNoLowerBoundRejected(): void
    {
        $this->expectException(ConfigException::class);
        FloorSources::lowestFromComposer('<8.0');
    }

    public function testReadsEverySource(): void
    {
        $dir = $this->project([
            'composer.json' => '{"require": {"php": "^7.4 || ^8.0"}}',
            'my-plugin.php' => "<?php\n/**\n * Plugin Name: Mine\n * Requires PHP: 7.4\n */\n",
            'readme.txt' => "=== Mine ===\nRequires at least: 6.0\nRequires PHP: 7.4\n",
            'style.css' => "/*\nTheme Name: T\nRequires PHP: 7.4\n*/\n",
        ]);
        $declared = (new FloorSources($dir))->read(['composer', 'plugin_header:my-plugin.php', 'readme', 'theme']);
        $this->assertSame(['composer.json' => '7.4', 'my-plugin.php' => '7.4', 'readme.txt' => '7.4', 'style.css' => '7.4'], $declared);
        $this->assertSame('7.4', FloorSources::agree($declared, '7.4'));
        $this->assertSame('7.4', FloorSources::agree($declared, null));
    }

    public function testMismatchNamesEveryFile(): void
    {
        try {
            FloorSources::agree(['composer.json' => '8.0', 'readme.txt' => '7.4'], '7.4');
            self::fail('expected mismatch');
        } catch (ConfigException $e) {
            $this->assertStringContainsString('config floor declares 7.4', $e->getMessage());
            $this->assertStringContainsString('composer.json declares 8.0', $e->getMessage());
            $this->assertStringContainsString('readme.txt declares 7.4', $e->getMessage());
        }
    }

    public function testMissingHeaderRejected(): void
    {
        $dir = $this->project(['readme.txt' => "=== Mine ===\n"]);
        $this->expectException(ConfigException::class);
        (new FloorSources($dir))->read(['readme']);
    }

    public function testPathOutOfTheRepositoryRejected(): void
    {
        $outside = $this->project(['plugin.php' => "Requires PHP: 7.4\n"]);
        $dir = $this->project([]);
        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage('must stay inside the repository');
        (new FloorSources($dir))->read(['plugin_header:../' . basename($outside) . '/plugin.php']);
    }

    public function testSymlinkOutOfTheRepositoryRejected(): void
    {
        $outside = $this->project(['style.css' => "Requires PHP: 7.4\n"]);
        $dir = $this->project([]);
        if (!@symlink($outside . '/style.css', $dir . '/style.css')) {
            $this->markTestSkipped('Creating symlinks is not allowed here.');
        }
        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage('must stay inside the repository');
        (new FloorSources($dir))->read(['theme']);
    }

    /** @param array<string, string> $files */
    private function project(array $files): string
    {
        $dir = sys_get_temp_dir() . '/wpfm-fs-' . bin2hex(random_bytes(4));
        mkdir($dir);
        foreach ($files as $name => $content) {
            file_put_contents("{$dir}/{$name}", $content);
        }
        return $dir;
    }
}
