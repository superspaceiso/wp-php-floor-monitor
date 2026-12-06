<?php

declare(strict_types=1);

namespace WpPhpFloorMonitor\Tests\Unit;

use PHPUnit\Framework\TestCase;
use WpPhpFloorMonitor\ConfigException;
use WpPhpFloorMonitor\Template;

final class TemplateTest extends TestCase
{
    public function testEveryPlaceholderRenders(): void
    {
        $values = array_fill_keys(array_merge(Template::FLOOR_PLACEHOLDERS, Template::CEILING_PLACEHOLDERS), 'x');
        $text = implode(' ', array_map(fn(string $p): string => '{{' . $p . '}}', array_keys($values)));
        $this->assertStringNotContainsString('{{', Template::render($text, $values));
    }

    public function testUnknownPlaceholderRejected(): void
    {
        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage('{{flor}}');
        Template::assertKnown('Drop PHP {{flor}}', Template::FLOOR_PLACEHOLDERS, 'title');
    }

    public function testCeilingPlaceholdersNotAllowedOnFloorTickets(): void
    {
        $this->expectException(ConfigException::class);
        Template::assertKnown('{{ceiling}}', Template::FLOOR_PLACEHOLDERS, 'title');
    }

    public function testValuesAreEscapedInBodiesButNotTrustedMarkdown(): void
    {
        $out = Template::render('{{floor}} {{trigger}}', ['floor' => '@team [x](y) <b>', 'trigger' => '**bold**']);
        $this->assertSame('\\@team \\[x\\](y) \\<b\\> **bold**', $out);
    }

    public function testTitlesArePlainTextOnOneLine(): void
    {
        $this->assertSame('Drop PHP 7.4 now', Template::render("Drop PHP {{floor}}\n now", ['floor' => '7.4'], false));
    }
}
