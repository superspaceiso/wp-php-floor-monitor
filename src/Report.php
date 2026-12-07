<?php

declare(strict_types=1);

namespace WpPhpFloorMonitor;

/**
 * The tracking issue body. Trigger sentences come from Watch::trigger().
 */
final class Report
{
    /**
     * @param array<string, mixed> $v view data
     */
    public static function trackingBody(array $v): string
    {
        $lines = [];
        if ($v['chart'] !== null) {
            $lines[] = $v['chart'];
            $lines[] = '';
        }

        $stateLabel = Rules::LABELS[$v['state']];
        if ($v['share'] !== null) {
            $lines[] = sprintf('Current state: **%s** — PHP %s and older on %s%% of WordPress sites', $stateLabel, $v['floor'], Markdown::percent($v['share']));
        } else {
            $lines[] = sprintf('Current state: **%s** — no valid PHP usage data this week', $stateLabel);
        }
        $lines[] = sprintf(
            'Core minimum PHP: %s · Last run: %s · Consecutive weeks below %s%%: %d',
            $v['core_min'] ?? 'unknown',
            $v['today'],
            Markdown::num($v['ready_below']),
            $v['consecutive'],
        );
        if ($v['ceiling'] !== null) {
            $lines[] = sprintf(
                'Ceiling: PHP %s and newer on %s · %s',
                $v['ceiling'],
                $v['ceiling_share'] === null ? 'no data' : Markdown::percent($v['ceiling_share']) . '%',
                Rules::LABELS[$v['ceiling_state']] ?? '–',
            );
        }
        $lines[] = 'Keepalive last succeeded: ' . ($v['keepalive_ok'] ?? 'never');

        $notes = array_values(array_filter($v['notes']));
        if ($notes !== []) {
            $lines[] = '';
            foreach ($notes as $note) {
                $lines[] = "> {$note}";
            }
        }

        $lines[] = '';
        $lines[] = $v['history_table'];

        if ($v['tickets'] !== []) {
            $lines[] = '**Tickets**';
            $lines[] = '';
            foreach ($v['tickets'] as $t) {
                $lines[] = "- #{$t['issue']} ({$t['id']}, {$t['scope']})";
            }
            $lines[] = '';
        }

        $lines[] = '<sub>Maintained by wp-php-floor-monitor. History: `history.json` on the `' . $v['data_branch'] . '` branch. Data: WordPress.org stats.</sub>';
        $lines[] = '';
        $lines[] = $v['state_comment'];
        return implode("\n", $lines) . "\n";
    }
}
