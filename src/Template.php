<?php

declare(strict_types=1);

namespace WpPhpFloorMonitor;

/**
 * {{placeholder}} rendering for ticket titles, bodies and the tracking issue title.
 *
 * Unknown placeholders are rejected when the config loads, so a typo shows up
 * on the next run rather than months later when the ticket finally opens.
 */
final class Template
{
    public const array FLOOR_PLACEHOLDERS = [
        'floor', 'next', 'share', 'weeks_below', 'ready_below', 'warn_below', 'core_min',
        'state', 'trigger', 'date', 'tracking_issue', 'chart_url', 'history_table',
    ];

    public const array CEILING_PLACEHOLDERS = ['ceiling', 'ceiling_share'];

    /**
     * Values that the monitor builds itself as markdown and must not be escaped.
     * Everything else is escaped before substitution.
     */
    private const array TRUSTED_MARKDOWN = ['trigger', 'history_table', 'tracking_issue', 'chart_url'];

    /** @return list<string> placeholder names used in $text */
    public static function placeholders(string $text): array
    {
        preg_match_all('/\{\{\s*([^{}]*?)\s*\}\}/', $text, $m);
        return array_values(array_unique($m[1]));
    }

    /**
     * @param list<string> $allowed
     * @throws ConfigException
     */
    public static function assertKnown(string $text, array $allowed, string $where): void
    {
        $unknown = array_diff(self::placeholders($text), $allowed);
        if ($unknown !== []) {
            throw new ConfigException(
                "Unknown placeholder(s) in {$where}: " . implode(', ', array_map(fn($p): string => '{{' . $p . '}}', $unknown))
                . '. Allowed: ' . implode(', ', array_map(fn(string $p): string => '{{' . $p . '}}', $allowed)),
            );
        }
    }

    /**
     * Titles are plain text on GitHub, so pass $markdown = false for them: values are
     * then inserted as-is (on one line) instead of markdown-escaped.
     *
     * @param array<string, string> $values
     */
    public static function render(string $text, array $values, bool $markdown = true): string
    {
        $out = (string) preg_replace_callback('/\{\{\s*([^{}]*?)\s*\}\}/', function (array $m) use ($values, $markdown): string {
            $name = $m[1];
            if (!array_key_exists($name, $values)) {
                throw new ConfigException("Placeholder {{{$name}}} has no value");
            }
            if (!$markdown || in_array($name, self::TRUSTED_MARKDOWN, true)) {
                return $values[$name];
            }
            return Markdown::escape($values[$name]);
        }, $text);
        if (!$markdown) {
            $out = trim((string) preg_replace('/\s+/', ' ', $out));
        }
        return $out;
    }
}
