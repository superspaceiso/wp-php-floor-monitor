<?php

declare(strict_types=1);

namespace WpPhpFloorMonitor;

use WpPhpFloorMonitor\Chart\ChartData;

/**
 * Pure text building: trigger sentences, placeholder values and the tracking issue body.
 */
final class Report
{
    /**
     * The {{trigger}} sentence for the floor.
     *
     * @param list<float> $recentShares valid shares, oldest first, ending with this week
     */
    public static function floorTrigger(string $state, string $floor, ?float $share, ?string $coreMin, float $readyBelow, float $warnBelow, int $weeksBelow, array $recentShares): string
    {
        $pct = fn(float $v): string => Markdown::percent($v) . '%';
        return match ($state) {
            Rules::CORE_DROPPED => "WordPress core now requires PHP {$coreMin}, above this project's floor of PHP {$floor}.",
            Rules::READY => sprintf(
                'PHP %s and older has been below %s%% for %d consecutive week%s (%s).',
                $floor,
                ChartData::num($readyBelow),
                $weeksBelow,
                $weeksBelow === 1 ? '' : 's',
                implode(', ', array_map($pct, array_slice($recentShares, -$weeksBelow))),
            ),
            Rules::APPROACHING => sprintf('PHP %s and older is down to %s of WordPress sites, under the %s%% warning threshold.', $floor, $pct((float) $share), ChartData::num($warnBelow)),
            Rules::WATCHING => sprintf('PHP %s and older is on %s of WordPress sites.', $floor, $pct((float) $share)),
            default => 'No valid PHP usage data this week.',
        };
    }

    public static function ceilingTrigger(string $state, string $ceiling, ?float $share, float $noticeAbove, float $readyAbove, int $weeksAbove): string
    {
        $pct = Markdown::percent((float) $share) . '%';
        return match ($state) {
            Rules::CEILING_ADOPTED => sprintf('PHP %s and newer has been at or above %s%% for %d consecutive week%s (now %s).', $ceiling, ChartData::num($readyAbove), $weeksAbove, $weeksAbove === 1 ? '' : 's', $pct),
            Rules::CEILING_EMERGING => sprintf('PHP %s and newer has reached %s of WordPress sites (notice threshold %s%%).', $ceiling, $pct, ChartData::num($noticeAbove)),
            Rules::CEILING_NONE => sprintf('PHP %s and newer is on %s of WordPress sites.', $ceiling, $pct),
            default => 'No valid PHP usage data this week.',
        };
    }

    /**
     * @param array<string, mixed> $v view data
     */
    public static function trackingBody(array $v): string
    {
        $lines = [];
        if ($v['chart_url'] !== null) {
            $lines[] = sprintf('![PHP %s usage chart](%s)', $v['floor'], $v['chart_url']);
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
            ChartData::num($v['ready_below']),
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
