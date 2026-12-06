<?php

declare(strict_types=1);

namespace WpPhpFloorMonitor;

final class Markdown
{
    /**
     * Escape a value for markdown so it can't add mentions, links, HTML or formatting.
     */
    public static function escape(string $value): string
    {
        $value = str_replace(["\r", "\n"], ' ', $value);
        return (string) preg_replace('/([\\\\`*_\[\]<>#!|@~&])/', '\\\\$1', $value);
    }

    /**
     * @param list<string> $headers
     * @param list<list<string>> $rows already-safe cell text
     */
    public static function table(array $headers, array $rows): string
    {
        $out = '| ' . implode(' | ', $headers) . " |\n";
        $out .= '|' . str_repeat(' --- |', count($headers)) . "\n";
        foreach ($rows as $row) {
            $out .= '| ' . implode(' | ', $row) . " |\n";
        }
        return $out;
    }

    public static function percent(float $value): string
    {
        return number_format($value, 1, '.', '');
    }
}
